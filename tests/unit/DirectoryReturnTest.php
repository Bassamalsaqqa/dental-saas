<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\DirectoryReturn;
use PHPUnit\Framework\TestCase;

final class DirectoryReturnTest extends TestCase
{
    public function testOnlyKnownListParametersCanCarryEncodedSearch(): void
    {
        $target = 'users?search=' . rawurlencode('طبيب %_') . '&role=2&status=active&page=2';
        self::assertSame($target, DirectoryReturn::normalize($target, ['users']));
        self::assertNull(DirectoryReturn::normalize($target, ['appointments']));
        foreach (['appointment', 'appointments', 'inventory', 'prescriptions'] as $path) {
            $target = $path . '?search=' . rawurlencode("سارة، O’Neil O'Neil 3/4") . '&page=2';
            self::assertSame($target, DirectoryReturn::normalize($target, [$path]));
            self::assertSame($target, DirectoryReturn::normalize($target . '&lang=ar', [$path]));
            self::assertNull(DirectoryReturn::normalize($target, ['users']));
            self::assertNull(DirectoryReturn::normalize($path . '?page=3%2F4', [$path]));
        }
        foreach ([
            'users?role=O%E2%80%99Neil', 'users?page=%D8%8C', 'users?search=%E2%80%99%252F',
            '//users?search=test', 'users/1?search=x', 'users?search=%2F%2Fexample.org',
            'users?search=%255c', 'users?search=%0d%0a', 'users?search=%26return_to%3D',
            'users?search=%zz', 'users?search=x&search=y', 'users?return_to=finance',
        ] as $invalid) {
            self::assertNull(DirectoryReturn::normalize($invalid, ['users']), $invalid);
        }
    }
}
