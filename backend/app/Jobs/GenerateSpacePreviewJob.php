<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\SpacePreviewConcept;
use App\Models\User;
use App\Services\CloudflareWorkersAiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class GenerateSpacePreviewJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 120;

    public function __construct(public int $conceptId)
    {
    }

    public function handle(CloudflareWorkersAiService $ai): void
    {
        $concept = SpacePreviewConcept::with('space.project')->find($this->conceptId);
        if (! $concept || in_array($concept->status, ['generated', 'approved'], true)) {
            return;
        }

        $space = $concept->space;
        $project = $space->project;

        $concept->update(['status' => 'processing', 'error_message' => null]);
        $space->update(['status' => 'processing']);
        $project->recordStatus('processing', 'Worker started generation');
        $project->save();

        $res = $ai->generateForConcept($concept);

        if ($res['status'] === 'generated') {
            $concept->update([
                'status' => 'generated',
                'generated_image_path' => $res['generated_image_path'],
                'preview_image_path' => $res['preview_image_path'],
                'prompt_used' => $res['prompt'],
                'neurons_estimated' => $res['neurons'],
                'generation_ms' => $res['ms'],
                'error_message' => null,
            ]);
            $space->update(['status' => 'ready']);
            $project->recordStatus('ready', 'Concept generated successfully');
            $project->save();

            // Notify Admin(s) via existing in-app notifications table
            try {
                $admins = User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->get();
                foreach ($admins as $admin) {
                    Notification::create([
                        'user_id' => $admin->id,
                        'type' => 'space_preview_generated',
                        'title' => 'معاينة مكان جديدة جاهزة للمراجعة',
                        'body' => "مشروع معاينة مكان (#{$project->id} — {$project->place_type}) تم توليده بنجاح.",
                        'data' => ['project_uuid' => $project->uuid, 'project_id' => $project->id],
                    ]);
                }
            } catch (\Throwable $e) {
                // Non-blocking notification
            }
        } elseif ($res['status'] === 'quota_wait') {
            $concept->update([
                'status' => 'quota_wait',
                'prompt_used' => $res['prompt'] ?? null,
                'error_message' => $res['error'] ?? 'Daily quota reached',
            ]);
            $space->update(['status' => 'quota_wait']);
            $project->recordStatus('quota_wait', 'Daily free quota reached — queued for next day or manual review');
            $project->save();
        } else {
            $concept->update([
                'status' => 'failed',
                'prompt_used' => $res['prompt'] ?? null,
                'error_message' => $res['error'] ?? 'Generation failed',
            ]);
            $space->update(['status' => 'needs_review']);
            $project->recordStatus('needs_review', $res['error'] ?? 'Generation failed — routed to manual review');
            $project->save();
        }
    }
}
