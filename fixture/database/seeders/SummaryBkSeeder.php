<?php

namespace Database\Seeders;

use App\Models\AbsenceBk;
use App\Models\CategoryBk;
use App\Models\DivisiPenjualan;
use App\Models\KetentuanBkName;
use App\Models\OmsetBkMonthly;
use App\Models\Sales;
use App\Models\SalesMeta;
use App\Models\VisitSchedule;
use Illuminate\Database\Seeder;

/**
 * Demo data for the summary-bk report fixture: 20 salesmen with a month of BK data (this month and last month),
 * 3 type-1 and 2 type-2 BK rule names. php artisan db:seed --class=SummaryBkSeeder
 */
class SummaryBkSeeder extends Seeder
{
    public function run(): void
    {
        $divisions = DivisiPenjualan::factory()->count(3)->create();
        $type1 = collect(['Semen', 'Cat', 'Keramik'])->map(fn (string $n) => KetentuanBkName::factory()->create(['name' => "BK {$n}", 'type' => 1]));
        $type2 = collect(['Target Bulanan', 'Insentif Area'])->map(fn (string $n) => KetentuanBkName::factory()->create(['name' => "BK {$n}", 'type' => 2]));

        foreach (range(1, 20) as $i) {
            $sales = Sales::factory()->create(['divisi_biaya_id' => $divisions[$i % 3]->id, 'status_txt' => $i === 20 ? 'resign' : 'salesman_aktif']);
            SalesMeta::factory()->create(['sales_id' => $sales->id, 'nip' => sprintf('NIP%05d-OLD', $i)]);
            SalesMeta::factory()->create(['sales_id' => $sales->id, 'nip' => sprintf('NIP%05d', $i)]);
            foreach ([now()->startOfMonth(), now()->subMonthNoOverflow()->startOfMonth()] as $month) {
                if ($i % 5 === 0) {
                    continue; // no trip this month: hidden by the default has_spd filter
                }
                $trip = VisitSchedule::factory()->create(['sales_id' => $sales->id, 'period_start' => $month->format('Y-m-d'), 'period_end' => $month->copy()->addDays(6)->format('Y-m-d')]);
                OmsetBkMonthly::factory()->create(['sales_id' => $sales->id, 'period_start' => $month->format('Y-m-d'),
                    'total_target_nominal' => '10000000.00', 'total_achievement_nominal' => (string) (6000000 + $i * 250000).'.00',
                    'total_target_qty' => 100, 'total_achievement_qty' => 50 + $i * 2]);
                AbsenceBk::factory()->create(['sales_id' => $sales->id, 'tanggal' => $month->format('Y-m-d'), 'nominal_bk' => '150000.00']);
                foreach ($type1 as $j => $rule) {
                    CategoryBk::factory()->create(['sales_id' => $sales->id, 'sales_visit_schedule_id' => $trip->id, 'ketentuan_name_id' => $rule->id,
                        'tanggal' => $month->format('Y-m-d'), 'nominal_bk' => (string) (25000 * ($j + 1)).'.00']);
                }
                CategoryBk::factory()->create(['sales_id' => $sales->id, 'ketentuan_name_id' => $type2[$i % 2]->id,
                    'tanggal' => $month->format('Y-m-d'), 'nominal_bk' => '300000.00']);
            }
        }
    }
}
