<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\PlatformFormResult;
use CodeIgniter\Exceptions\PageNotFoundException;

/** A result belongs to one operator, one redirect and, for a clinic reset, the reviewed administrator. */
final class PlatformAccountResult
{
    public static function issue(string $path, bool $success, string $label, array $args = [], ?int $administrator = null): string
    {
        return PlatformFormResult::issue(session(), 'account/'.$path, compact('success', 'label', 'args', 'administrator'));
    }

    public static function redirect(string $path, bool $success, string $label, array $args = [], ?int $administrator = null)
    {
        $token = self::issue($path, $success, $label, $args, $administrator);
        return redirect()->to(base_url($path.'?result='.$token));
    }

    /** Keep the reviewed clinic and candidate visible even when a repair removes the dialog. */
    public static function administratorChange(string $path, int $clinic, int $user, array|string $outcome)
    {
        $success = is_array($outcome) && $outcome['success'];
        $label = is_string($outcome) ? $outcome : 'UI.clinicAdminCode_'.$outcome['code'];
        // The candidate or a role can change while the administrator ID stays the same.
        if ($label === 'UI.clinicAdminCode_stale_state') $label = 'UI.adminReviewChanged';
        $administrator = $success && $path === "controlplane/clinics/$clinic" ? $user : null;
        $args = [];
        $token = PlatformFormResult::issue(session(), 'account/'.$path,
            compact('success', 'label', 'args', 'administrator', 'clinic', 'user'));
        return redirect()->to(base_url($path.'?result='.$token));
    }

    public static function membershipChange(int $user, int $clinic, array $result)
    {
        $path = "controlplane/users/$user";
        $token = PlatformFormResult::issue(session(), 'account/'.$path, [
            'success'=>$result['success'], 'label'=>ClinicMembershipService::resultLabel($result),
            'args'=>[], 'administrator'=>null, 'clinic'=>$clinic, 'user'=>$user,
            'reviewMembership'=>!empty($result['requires_review']),
        ]);
        return redirect()->to(base_url($path.'?result='.$token));
    }

    public static function take(string $path, mixed $token, ?int $administrator = null): ?array
    {
        if ($token === null) return null;
        try {
            $result = PlatformFormResult::take(session(), 'account/'.$path, $token, review: static function (array $result) use ($administrator) {
                if ($result['administrator'] !== null && $administrator !== $result['administrator']) {
                    throw new PageNotFoundException();
                }
                return $result;
            });
        } catch (PageNotFoundException) {
            return ['success'=>null, 'error'=>lang('PlatformAccount.resultUnavailable')];
        }
        $message = lang($result['label'], $result['args']);
        if (!empty($result['user'])) {
            $message = lang('Studio.platformAccountId')." \u{2066}#{$result['user']}\u{2069} · ".$message;
        }
        if (!empty($result['clinic'])) {
            $message = lang('Studio.platformClinic')." \u{2066}#{$result['clinic']}\u{2069} · ".$message;
        }
        return [
            'success'=>$result['success'] ? $message : null,
            'error'=>$result['success'] ? null : $message,
            'token'=>$result['languageRetry'],
        ] + (!empty($result['reviewMembership']) ? ['reviewClinic'=>$result['clinic']] : []);
    }
}
