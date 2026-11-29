<?php

namespace App\Console\Commands;

use App\Models\Bacenta;
use Illuminate\Console\Command;

class FixBacentaZoneMismatches extends Command
{
    protected $signature = 'bacentas:fix-zone-mismatches {--fix : Detach the mismatched zones (default only lists them)}';

    protected $description = 'List bacentas whose zone is in a different region; with --fix, keep the bacenta in its region and detach it from that zone';

    public function handle()
    {
        $mismatched = Bacenta::with(['zone.region', 'region'])
            ->whereNotNull('zone_id')
            ->get()
            ->filter(fn (Bacenta $b) => $b->zone && (int) $b->zone->region_id !== (int) $b->region_id)
            ->values();

        if ($mismatched->isEmpty()) {
            $this->info('No bacentas with a zone in another region.');
            return self::SUCCESS;
        }

        $this->table(
            ['Bacenta', 'Name', 'Region (kept)', 'Zone (detached)', 'Zone\'s region'],
            $mismatched->map(fn (Bacenta $b) => [
                $b->id,
                $b->name,
                $b->region?->name ?? "#{$b->region_id}",
                $b->zone->name,
                $b->zone->region?->name ?? "#{$b->zone->region_id}",
            ])
        );

        if (!$this->option('fix')) {
            $this->line("{$mismatched->count()} mismatched. Run again with --fix to detach these zones.");
            return self::SUCCESS;
        }

        foreach ($mismatched as $bacenta) {
            $bacenta->update(['zone_id' => null]);
            $bacenta->syncHierarchyCopies();
        }
        $this->info("Detached {$mismatched->count()} bacenta(s) from zones in other regions.");

        return self::SUCCESS;
    }
}
