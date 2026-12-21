<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\RoleModel;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Exercise the writer without a connection or a model constructor. */
final class RolePermissionChangesTest extends TestCase
{
    private function role(BaseConnection $db): RoleModel
    {
        return new class($db) extends RoleModel {
            public function __construct(BaseConnection $db)
            {
                $this->db = $db;
            }

            public function decisions(int $roleId, bool $lock = false): array
            {
                TestCase::assertSame(7, $roleId);
                TestCase::assertTrue($lock);
                return [11 => 1, 12 => 0, 13 => 1, 14 => 0];
            }
        };
    }

    public function testReorderedRepeatedGrantsNeedNoWritesAndReturnTheUniqueGrantCount(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->expects(self::never())->method('table');
        self::assertSame(2, $this->role($db)->assignPermissions(7, ['13', 11, 13]));
    }

    #[TestWith([[11], [13], true, 1])]
    #[TestWith([[], [11, 13], true, true])]
    #[TestWith([[13], [11], false, false])]
    public function testRemovalOnlyTargetsOmittedGrants(array $wanted, array $removed, bool $success, int|bool $result): void
    {
        $db = $this->createMock(BaseConnection::class);
        $delete = $this->createMock(BaseBuilder::class);
        $db->expects(self::once())->method('table')->with('role_permissions')->willReturn($delete);
        $delete->expects(self::once())->method('where')->with('role_id', 7)->willReturnSelf();
        $delete->expects(self::once())->method('whereIn')->with('permission_id', $removed)->willReturnSelf();
        $delete->expects(self::once())->method('delete')->willReturn($success);
        self::assertSame($result, $this->role($db)->assignPermissions(7, $wanted));
    }

    #[TestWith([1, 4])]
    #[TestWith([false, false])]
    public function testOnlyNewDecisionsAreInsertedAndSelectedDenialsAreUpdated(int|bool $inserted, int|bool $result): void
    {
        $db = $this->createMock(BaseConnection::class);
        $update = $this->createMock(BaseBuilder::class);
        $insert = $this->createMock(BaseBuilder::class);
        $db->expects(self::exactly(2))->method('table')->with('role_permissions')->willReturn($update, $insert);
        $update->expects(self::once())->method('where')->with('role_id', 7)->willReturnSelf();
        $update->expects(self::once())->method('whereIn')->with('permission_id', [12])->willReturnSelf();
        $update->expects(self::once())->method('update')->with(['granted'=>1])->willReturn(true);
        $insert->expects(self::once())->method('insertBatch')
            ->with([['role_id'=>7, 'permission_id'=>15, 'granted'=>1]])->willReturn($inserted);
        self::assertSame($result, $this->role($db)->assignPermissions(7, [11, 12, 13, 15]));
    }
}
