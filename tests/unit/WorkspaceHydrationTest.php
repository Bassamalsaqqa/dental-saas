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
        $rows = (new PatientWorkspaceHistoryService($db, includeExaminations: true))->workspaceRows(7, 11, [
            'timeline' => $page(range(1,100)), 'treatments' => $page([101,3,2,1]),
        ]);
        self::assertSame([range(1,100),[101]], $batches);
        self::assertSame([101,3,1], array_column($rows['treatments']['treatments'], 'id'));
        self::assertSame(array_merge([1],range(3,100)), array_column($rows['timeline']['treatments'], 'id'));
        self::assertSame([], $rows['timeline']['appointments']);
    }

    public function testDisjointPagesKeepTypeScopeAndFinanceProjection(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('fieldExists')->willReturn(false);
        $db->method('prefixTable')->willReturnArgument(0);
        $db->method('escapeIdentifiers')->willReturnArgument(0);
        $tables = $predicates = $fields = [];
        $db->expects(self::exactly(2))->method('table')->willReturnCallback(
            function ($table) use (&$tables, &$predicates, &$fields) {
                $tables[] = $table;
                $builder = $this->getMockBuilder(BaseBuilder::class)->disableOriginalConstructor()
                    ->onlyMethods(['select', 'join', 'where', 'whereIn', 'get'])->getMock();
                $builder->method('join')->willReturnSelf();
                $builder->method('select')->willReturnCallback(function ($sql) use ($builder, $table, &$fields) {
                    $fields[$table][] = $sql;
                    return $builder;
                });
                $builder->method('where')->willReturnCallback(function ($key, $value) use ($builder, $table, &$predicates) {
                    $predicates[$table][$key] = $value;
                    return $builder;
                });
                $builder->expects(self::once())->method('whereIn')->with('h.id', [1, 2])->willReturnSelf();
                $result = $this->createMock(BaseResult::class);
                $result->method('getResultArray')->willReturn([['id'=>2,'type'=>$table], ['id'=>1,'type'=>$table]]);
                $builder->method('get')->willReturn($result);
                return $builder;
            }
        );
        $key = fn($type, $id) => ['event_type'=>$type, 'id'=>$id];
        $rows = (new PatientWorkspaceHistoryService($db, true, includeExaminations: true))->workspaceRows(7, 11, [
            'timeline'=>['items'=>[$key('examination', 1), $key('treatment', 1)]],
            'examinations'=>['items'=>[$key('examination', 2)]],
            'treatments'=>['items'=>[$key('treatment', 2)]],
        ]);
        self::assertSame(['examinations h', 'treatments h'], $tables);
        foreach (['examinations', 'treatments'] as $name) {
            $table = $name . ' h';
            self::assertSame(['h.clinic_id'=>7, 'h.patient_id'=>11], $predicates[$table]);
            self::assertSame([['id'=>1,'type'=>$table]], $rows['timeline'][$name]);
            self::assertSame([['id'=>2,'type'=>$table]], $rows[$name][$name]);
        }
        self::assertStringNotContainsString('clinical_charge', implode(',', $fields['examinations h']));
        self::assertStringContainsString('clinical_charge_invoice_balance', $fields['treatments h'][0]);
        self::assertStringContainsString('clinical_charge_invoice_unit', $fields['treatments h'][1]);
    }
}
