<?php

namespace Tests\Unit;

use App\Services\PatientWorkspaceHistoryService;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use PHPUnit\Framework\TestCase;

final class WorkspaceHydrationTest extends TestCase
{
    public function testOverlapAndCursorTailShareOnlyRequestedRows(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $builder = $this->getMockBuilder(BaseBuilder::class)->disableOriginalConstructor()
            ->onlyMethods(['select', 'join', 'where', 'whereIn', 'get'])->getMock();
        $db->expects(self::exactly(2))->method('table')->with('treatments h')->willReturn($builder);
        $builder->method('select')->willReturnCallback(function ($fields) use ($builder) {
            self::assertStringNotContainsString('clinical_charge', $fields);
            return $builder;
        });
        $builder->method('join')->willReturnSelf();
        $builder->method('where')->willReturnSelf();
        $batches = [];
        $builder->method('whereIn')->willReturnCallback(function ($field, $ids) use (&$batches, $builder) {
            self::assertSame('h.id', $field);
            $batches[] = $ids;
            return $builder;
        });
        $builder->method('get')->willReturnCallback(function () use (&$batches) {
            $result = $this->createMock(BaseResult::class);
            $ids = array_diff(array_reverse(end($batches)), [2]);
            $result->method('getResultArray')->willReturn(array_map(fn($id) => ['id' => $id], $ids));
            return $result;
        });
        $page = fn($ids) => ['items' => array_map(fn($id) => ['event_type'=>'treatment', 'id'=>$id], $ids)];
        $rows = (new PatientWorkspaceHistoryService($db))->workspaceRows(7, 11, [
            'timeline' => $page(range(1,100)), 'treatments' => $page([101,3,2,1]),
        ]);
        self::assertSame([range(1,100),[101]], $batches);
        self::assertSame([101,3,1], array_column($rows['treatments']['treatments'], 'id'));
        self::assertSame(array_merge([1],range(3,100)), array_column($rows['timeline']['treatments'], 'id'));
        self::assertSame([], $rows['timeline']['appointments']);
    }
}
