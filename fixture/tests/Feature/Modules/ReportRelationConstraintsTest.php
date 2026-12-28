<?php

namespace Tests\Feature\Modules;

use App\Models\AbsenceBk;
use App\Models\CategoryBk;
use App\Models\KetentuanBkName;
use App\Models\Sales;
use Tests\TestCase;

/**
 * Kit fixture (not generated): sales-activity.yaml reads relations that carry their own where
 * (Sales::categoryBkApproved, Sales::absenceBkPaid). The aggregate, pivot, latest and detail paths must all
 * honour it, so rows outside the constraint count nowhere.
 */
class ReportRelationConstraintsTest extends TestCase
{
    public function test_relation_constraints_apply_to_aggregates_pivots_latest_and_detail(): void
    {
        $row = Sales::factory()->create(['tenant_id' => '1', 'status_txt' => 'salesman_aktif', 'type' => 1]);
        $rule = KetentuanBkName::factory()->create();
        $day = now()->startOfMonth()->addDay()->toDateString();
        CategoryBk::factory()->create(['sales_id' => $row->id, 'ketentuan_name_id' => $rule->id, 'tanggal' => $day, 'nominal_bk' => 100, 'approved' => true]);
        CategoryBk::factory()->create(['sales_id' => $row->id, 'ketentuan_name_id' => $rule->id, 'tanggal' => $day, 'nominal_bk' => 999, 'approved' => false]);
        $paid = AbsenceBk::factory()->create(['sales_id' => $row->id, 'tanggal' => $day, 'nominal_bk' => 10, 'paid_at' => $day.' 08:00:00']);
        AbsenceBk::factory()->create(['sales_id' => $row->id, 'tanggal' => $day, 'nominal_bk' => 999, 'paid_at' => null]); // newer, unpaid

        $user = $this->userWith([(string) config('sales-activities.permissions.view')], ['tenant_id' => '1']);
        $period = ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->endOfMonth()->toDateString()];
        $list = $this->getJson('/api/sales-activities?'.http_build_query($period + ['per_page' => 100]), $this->bearer($user))->assertOk();
        $item = collect((array) $list->json('data'))->firstWhere('id', $row->id);
        $this->assertIsArray($item);

        $this->assertEquals(100, $item['bk_total']);                       // withSum over the relation
        $this->assertEquals(1, $item['pivot']['rule_count_'.$rule->id]);   // pivot query agrees with it
        $this->assertEquals(10, $item['last_paid_bk']);                    // newest paid row, not the newer unpaid one

        $this->app['auth']->forgetGuards();
        $detail = $this->getJson('/api/sales-activities/'.$row->id.'/detail?'.http_build_query($period), $this->bearer($user))->assertOk();
        $this->assertSame([$paid->id], array_column((array) $detail->json('data'), 'id'));
    }
}
