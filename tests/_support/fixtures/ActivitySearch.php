<?php
// Synthetic actor matching for the two standalone export processes only.
namespace CodeIgniter\Database;

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../../../system/Database/RawSql.php';
require __DIR__ . '/../../../app/Libraries/PersonNameSearch.php';

class BaseConnection
{
    public string $likeEscapeChar = '!';
    public string $DBDriver = 'MySQLi';
}

abstract class BaseBuilder
{
    protected bool $group = false;
    private array $likes = [];

    public function db(): BaseConnection { return new BaseConnection(); }
    public function groupStart(): self { $this->group = true; return $this; }
    public function groupEnd(): self { $this->group = false; return $this; }
    public function like($key, $value): self
    {
        check($this->group, 'actor search grouped');
        if ($key instanceof RawSql) {
            check(str_contains((string) $key, "CONCAT_WS(' ', users.first_name, users.last_name)"), 'actor full name');
            $key = 'users.full_name';
        }
        $this->likes[$key] = strtr($value, ['!!'=>'!', '!%'=>'%', '!_'=>'_']);
        return $this;
    }

    public function orLike($key, $value): self { return $this->like($key, $value); }

    protected function matchesActor(array $row): bool
    {
        foreach ($this->likes as $key => $term) {
            $text = $key === 'users.full_name' ? trim($row['first_name'].' '.$row['last_name'])
                : (string) $row[explode('.', $key)[1]];
            if (str_contains($text, $term)) return true;
        }
        return !$this->likes;
    }
}
