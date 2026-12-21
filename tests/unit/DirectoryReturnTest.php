<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\DirectoryReturn;
use PHPUnit\Framework\TestCase;

final class DirectoryReturnTest extends TestCase
{
    public function testRoleReturnsRemainInTheOriginatingWorkspace(): void
    {
        foreach (['roles', 'controlplane/roles'] as $directory) {
            $target = $directory . '?search=' . rawurlencode('طبيب أسنان') . '&status=inactive&page=3&record=14';
            self::assertSame($target, DirectoryReturn::normalize($target, [$directory]));
            self::assertNull(DirectoryReturn::normalize($target, [$directory === 'roles' ? 'controlplane/roles' : 'roles']));
            $target = $directory.'?search='.rawurlencode('طبيب, Doctor (Part-time)').'&page=2&record=4';
            self::assertSame($target, DirectoryReturn::normalize($target, [$directory]));
            foreach (['?page=0', '?record=1e4', '?status=draft', '?return_to=users', '/3/edit',
                      '?search=Dr%252F', '?search=%2F%2F', '?search=x%26return_to%3Dusers'] as $invalid) {
                self::assertNull(DirectoryReturn::normalize($directory . $invalid, [$directory]));
            }
        }
    }

    public function testStockReceiptKeepsTheSearchAndPageOfItsMovement(): void
    {
        $filters = ['movement_type'=>'receive_stock', 'inventory_id'=>'0', 'date_from'=>'2026-12-01',
            'date_to'=>'2026-12-20', 'q'=>"دواء، 1/2 (O'Neil)", 'limit'=>'25', 'page'=>'3'];
        $target = 'inventory/movements?' . http_build_query($filters, '', '&', PHP_QUERY_RFC3986);
        self::assertSame($target, DirectoryReturn::normalize($target . '&lang=ar', ['inventory']));
        self::assertSame($target, DirectoryReturn::normalize('inventory/movements?' . http_build_query($filters), ['inventory']));
        self::assertNull(DirectoryReturn::normalize($target, ['users']));
        foreach (['&return_to=finance', '&q=x', '&lookup=items', '&search=x'] as $suffix) {
            self::assertNull(DirectoryReturn::normalize($target . $suffix, ['inventory']));
        }
        foreach (['q=%2F%2Fexample.org','q=%255c','q=%26return_to%3Dusers','q=%0A','limit=2%2F3'] as $bad) {
            self::assertNull(DirectoryReturn::normalize('inventory/movements?'.$bad, ['inventory']));
        }
    }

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
