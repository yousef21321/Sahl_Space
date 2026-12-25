<?php

namespace App\Console\Commands;

use App\Models\SpacePreviewProject;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class SpacePreviewCleanupCommand extends Command
{
    protected $signature = 'space-preview:cleanup';
    protected $description = 'Delete expired original photos, previews, and unconfirmed tracking data for Space Preview';

    public function handle(): int
    {
        $now = now();
        $origDeleted = 0;
        $prevDeleted = 0;

        // 1. Delete expired originals (skip deposit-paid projects needed for fulfillment)
        $origProjects = SpacePreviewProject::whereNull('deposit_paid_at')
            ->whereNotNull('originals_expire_at')
            ->where('originals_expire_at', '<=', $now)
            ->with('spaces')
            ->get();

        foreach ($origProjects as $proj) {
            foreach ($proj->spaces as $sp) {
                if ($sp->primary_image_path) {
                    Storage::disk('public')->delete($sp->primary_image_path);
                    $origDeleted++;
                }
                if ($sp->primary_work_path) {
                    Storage::disk('local')->delete($sp->primary_work_path);
                }
                foreach ((array) $sp->original_images as $img) {
                    if (! empty($img['path'])) Storage::disk('public')->delete($img['path']);
                    if (! empty($img['work_path'])) Storage::disk('local')->delete($img['work_path']);
                }
                $sp->update(['original_images' => [], 'primary_image_path' => null, 'primary_work_path' => null]);
            }
            $proj->update(['originals_expire_at' => null]);
        }

        // 2. Delete expired previews (skip deposit-paid projects)
        $prevProjects = SpacePreviewProject::whereNull('deposit_paid_at')
            ->whereNotNull('previews_expire_at')
            ->where('previews_expire_at', '<=', $now)
            ->with('spaces.concepts')
            ->get();

        foreach ($prevProjects as $proj) {
            foreach ($proj->spaces as $sp) {
                foreach ($sp->concepts as $c) {
                    if ($c->generated_image_path) Storage::disk('local')->delete($c->generated_image_path);
                    if ($c->preview_image_path) {
                        Storage::disk('public')->delete($c->preview_image_path);
                        $prevDeleted++;
                    }
                    $c->update(['generated_image_path' => null, 'preview_image_path' => null]);
                }
            }
            $proj->update(['previews_expire_at' => null]);
        }

        // 3. Delete old unconfirmed project records past data retention window
        $dataDeleted = SpacePreviewProject::whereNull('deposit_paid_at')
            ->whereNotNull('data_expire_at')
            ->where('data_expire_at', '<=', $now)
            ->delete();

        $this->info("SpacePreview cleanup complete: originals={$origDeleted}, previews={$prevDeleted}, projects={$dataDeleted}");
        return self::SUCCESS;
    }
}
