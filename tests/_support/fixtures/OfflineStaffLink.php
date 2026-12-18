<?php

declare(strict_types=1);

use App\Services\WhatsAppStaffText;

/**
 * CLI scenario only. All state belongs to one synthetic run. The test supplies
 * verified app context, current directory rows and trusted transport metadata.
 * A directory revision changes on revocation, reassignment or recycled numbers.
 */
final class OfflineStaffLink
{
    public array $session = [];
    public array $directory = [];
    public int $seconds = 0;
    private array $pending = [];
    private array $links = [];
    private array $suppressed = [];
    private array $seen = [];
    private int $sequence = 0;

    /** Trusted directory event, independent of the app session and inbound traffic. */
    public function reviseMembership(int $index, int $actor, bool $active): void
    {
        $row = $this->directory[$index];
        $sender = $row['sender'];
        $this->directory[$index] = [
            'actor' => $actor, 'activeMember' => $active, 'revision' => $row['revision'] + 1,
        ] + $row;
        $binding = $this->links[$sender] ?? $this->pending[$sender] ?? null;
        if ($binding && $binding['clinic'] === $row['clinic']) {
            unset($this->links[$sender], $this->pending[$sender]);
        }
    }

    private function selected(int $actor, int $clinic): bool
    {
        return $actor > 0 && $clinic > 0 && ($this->session['verified'] ?? null) === true
            && ($this->session['actor'] ?? null) === $actor && ($this->session['clinic'] ?? null) === $clinic;
    }

    private function resolve(string $sender, int $clinic): ?array
    {
        if ($sender === '' || $clinic <= 0 || isset($this->suppressed[$clinic][$sender])) {
            return null;
        }
        $owners = [];
        $matches = [];
        foreach ($this->directory as $row) {
            if (($row['sender'] ?? null) !== $sender) {
                continue;
            }
            if (!is_int($row['actor'] ?? null) || $row['actor'] <= 0) {
                return null;
            }
            $owners[$row['actor']] = true;
            if (($row['clinic'] ?? null) === $clinic) {
                $matches[] = $row;
            }
        }
        if (count($owners) !== 1 || count($matches) !== 1) {
            return null;
        }
        $row = $matches[0];
        if (!is_int($row['revision'] ?? null) || $row['revision'] <= 0 || !WhatsAppStaffText::eligible($row)) {
            return null;
        }
        return $row;
    }

    /** Display only to the selected app actor. Predictable fixture values have no live use. */
    public function begin(string $sender): ?string
    {
        $clinic = $this->session['clinic'] ?? null;
        $row = is_int($clinic) ? $this->resolve($sender, $clinic) : null;
        if (!$row || !$this->selected($row['actor'], $clinic) || isset($this->links[$sender])) {
            return null;
        }
        $code = 'LINK-' . ++$this->sequence;
        $this->pending[$sender] = [
            'actor' => $row['actor'], 'clinic' => $clinic, 'revision' => $row['revision'],
            'generation' => $this->sequence, 'digest' => hash('sha256', $code), 'until' => $this->seconds + 60,
        ];
        return $code;
    }

    public function disconnect(string $sender): bool
    {
        $binding = $this->links[$sender] ?? $this->pending[$sender] ?? null;
        if (!$binding || !$this->selected($binding['actor'], $binding['clinic'])) {
            return false;
        }
        unset($this->links[$sender], $this->pending[$sender]);
        return true;
    }

    /** Only the body is message content. The synthetic adapter supplies the other arguments. */
    public function inbound(string $event, string $lane, string $sender, int $clinic, string $body): array
    {
        $silent = ['status' => 'silent'];
        if ($event === '' || isset($this->seen[$event])) {
            return $silent;
        }
        $this->seen[$event] = true;
        if (WhatsAppStaffText::isOptOut($body)) {
            $this->suppressed[$clinic][$sender] = true;
            if (($this->links[$sender]['clinic'] ?? $this->pending[$sender]['clinic'] ?? null) === $clinic) {
                unset($this->links[$sender], $this->pending[$sender]);
            }
            return ['status' => 'opt_out'];
        }
        if ($lane !== 'staff') {
            return $silent;
        }
        $row = $this->resolve($sender, $clinic);
        $binding = $this->pending[$sender] ?? $this->links[$sender] ?? null;
        if (!$row || !$binding || $binding['clinic'] !== $clinic || $binding['actor'] !== $row['actor']
            || $binding['revision'] !== $row['revision']) {
            return $silent;
        }
        if (isset($binding['digest'])) {
            if ($this->seconds >= $binding['until'] || !hash_equals($binding['digest'], hash('sha256', $body))) {
                return $silent;
            }
            unset($this->pending[$sender], $binding['digest'], $binding['until']);
            $this->links[$sender] = $binding;
            return ['status' => 'linked'];
        }
        if (str_starts_with($body, 'LINK-')) {
            return $silent;
        }
        $staff = new WhatsAppStaffText(function (int $actor, int $clinic) use ($sender, $binding) {
            $fresh = $this->resolve($sender, $clinic);
            if (($this->links[$sender] ?? null) !== $binding || !$fresh
                || $fresh['actor'] !== $actor || $fresh['revision'] !== $binding['revision']) {
                return null;
            }
            return ['connected' => true] + $fresh;
        });
        $reply = $staff->reply($binding['actor'], $clinic, $body);
        if (isset($reply['path'])) {
            $path = $reply['path'];
            unset($reply['path']);
            // Simulate opening the app. No authority or clinic switch in a URL.
            $reply['open'] = function () use ($binding, $clinic, $staff, $body, $path): ?string {
                if (!$this->selected($binding['actor'], $clinic)) {
                    return null;
                }
                $fresh = $staff->reply($binding['actor'], $clinic, $body);
                return ($fresh['path'] ?? null) === $path ? $path : null;
            };
        }
        return $reply;
    }
}
