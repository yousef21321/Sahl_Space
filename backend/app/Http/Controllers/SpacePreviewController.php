<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateSpacePreviewJob;
use App\Models\Notification;
use App\Models\Product;
use App\Models\SpacePreviewConcept;
use App\Models\SpacePreviewPlacement;
use App\Models\SpacePreviewProject;
use App\Models\SpacePreviewSetting;
use App\Models\SpacePreviewSpace;
use App\Models\Ticket;
use App\Models\User;
use App\Services\CloudflareWorkersAiService;
use App\Services\SpacePreviewRecommendationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SpacePreviewController extends Controller
{
    public function __construct(
        private SpacePreviewRecommendationService $recommender,
        private CloudflareWorkersAiService $ai,
    ) {}

    private function productCutoutInfo(Product $p): array
    {
        $meta = is_array($p->space_preview_meta) ? $p->space_preview_meta : [];
        $cutoutPath = $meta['cutout_path'] ?? null;
        $hasCleanCutout = $cutoutPath && Storage::disk('public')->exists($cutoutPath);

        $bestUrl = null;
        $bestArea = -1;
        $gallery = [];
        foreach ($p->images as $img) {
            $url = '/storage/' . $img->image_url;
            $gallery[] = ['id' => $img->id, 'url' => $url, 'path' => $img->image_url];
            $full = Storage::disk('public')->path($img->image_url);
            $sz = @getimagesize($full);
            $area = $sz ? ($sz[0] * $sz[1]) : 0;
            if ($area > $bestArea) {
                $bestArea = $area;
                $bestUrl = $url;
            }
        }
        $fallback = $bestUrl ?: ($gallery[0]['url'] ?? null);

        return [
            'image_url' => $fallback,
            'cutout_url' => $hasCleanCutout ? ('/storage/' . $cutoutPath . '?v=' . (@filemtime(Storage::disk('public')->path($cutoutPath)) ?: 1)) : $fallback,
            'has_clean_cutout' => $hasCleanCutout,
            'gallery' => $gallery,
        ];
    }

    public function presets()
    {
        $catalog = Product::spacePreviewEligible()
            ->with(['images', 'variants', 'mainCategory'])
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Product $p) => $p->images->count() > 0 && $this->recommender->liveUnitPriceEgp($p) > 0)
            ->values()
            ->map(function (Product $p) {
                $imgInfo = $this->productCutoutInfo($p);
                $dimsCm = $this->recommender->extractDimensionsCm($p);
                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'slug' => $p->slug,
                    'price_egp' => $this->recommender->liveUnitPriceEgp($p),
                    'material' => $p->material ?: 'wood',
                    'manufacturing_method' => $p->manufacturing_method ?: 'cnc',
                    'dimensions' => $this->recommender->extractDimensions($p),
                    'width_cm' => $dimsCm['w'],
                    'height_cm' => $dimsCm['h'],
                    'image_url' => $imgInfo['image_url'],
                    'cutout_url' => $imgInfo['cutout_url'],
                    'has_clean_cutout' => $imgInfo['has_clean_cutout'],
                    'gallery' => $imgInfo['gallery'],
                    'is_launch_set' => in_array($p->id, SpacePreviewRecommendationService::LAUNCH_SET_IDS, true),
                ];
            });

        $installRules = SpacePreviewSetting::getVal('installation_rules', config('space_preview.defaults.installation_rules'));
        $quota = $this->ai->getTodayQuota();

        return response()->json([
            'preset_version' => config('space_preview.preset_version', 'v1'),
            'presets' => array_values(config('space_preview.presets', [])),
            'installation_rules' => $installRules,
            'catalog' => $catalog,
            'quota' => [
                'available' => $this->ai->hasQuotaAvailable(),
                'used' => $quota->neurons_used,
                'limit' => $quota->neurons_limit,
            ],
        ]);
    }

    public function createProject(Request $request)
    {
        $data = $request->validate([
            'place_type' => 'required|string|in:restaurant,cafe,office,shop,apartment,villa,custom',
            'custom_place_description' => 'nullable|string|max:500',
            'processing_consent' => 'required|boolean|accepted',
            'marketing_consent' => 'nullable|boolean',
        ]);

        $origDays = (int) SpacePreviewSetting::getVal('retention_originals_days', config('space_preview.defaults.retention_originals_days', 7));
        $prevDays = (int) SpacePreviewSetting::getVal('retention_previews_days', config('space_preview.defaults.retention_previews_days', 30));
        $dataDays = (int) SpacePreviewSetting::getVal('retention_data_days', config('space_preview.defaults.retention_data_days', 90));
        $regenLimit = (int) SpacePreviewSetting::getVal('free_regen_limit', config('space_preview.defaults.free_regen_limit', 2));

        $project = SpacePreviewProject::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $request->user()?->id,
            'place_type' => $data['place_type'],
            'preset_version' => config('space_preview.preset_version', 'v1'),
            'custom_place_description' => $data['custom_place_description'] ?? null,
            'status' => 'draft',
            'processing_consent' => true,
            'marketing_consent' => (bool) ($data['marketing_consent'] ?? false),
            'regen_limit' => $regenLimit,
            'status_history' => [['from' => null, 'to' => 'draft', 'reason' => 'Project created', 'at' => now()->toIso8601String()]],
            'originals_expire_at' => now()->addDays($origDays),
            'previews_expire_at' => now()->addDays($prevDays),
            'data_expire_at' => now()->addDays($dataDays),
        ]);

        return response()->json([
            'project_id' => $project->id,
            'uuid' => $project->uuid,
            'place_type' => $project->place_type,
        ], 201);
    }

    public function createSpace(Request $request, string $uuid)
    {
        $project = SpacePreviewProject::where('uuid', $uuid)->firstOrFail();

        $data = $request->validate([
            'room_type' => 'required|string|max:60',
            'input_mode' => 'nullable|in:photo,plan',
            'answers' => 'nullable|array',
        ]);

        $space = SpacePreviewSpace::create([
            'project_id' => $project->id,
            'room_type' => $data['room_type'],
            'input_mode' => $data['input_mode'] ?? 'photo',
            'status' => 'draft',
            'answers' => $data['answers'] ?? [],
            'original_images' => [],
        ]);

        return response()->json([
            'space_id' => $space->id,
            'room_type' => $space->room_type,
        ], 201);
    }

    public function uploadMedia(Request $request, int $id)
    {
        $space = SpacePreviewSpace::with('project')->findOrFail($id);

        $request->validate([
            'images' => 'required|array|min:1|max:6',
            'images.*' => 'required|file|mimes:jpg,jpeg,png,webp|max:10240',
            'primary_index' => 'nullable|integer|min:0|max:5',
        ]);

        $primaryIndex = (int) $request->input('primary_index', 0);
        $saved = [];

        foreach ($request->file('images') as $idx => $file) {
            $imgInfo = @getimagesize($file->getRealPath());
            if (! $imgInfo || ! in_array($imgInfo['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return response()->json(['message' => 'صورة غير صالحة. يرجى رفع صور JPG أو PNG أو WebP حقيقية.'], 422);
            }

            $hash = Str::random(16);
            $publicRel = "space-preview/uploads/{$space->id}/{$hash}.jpg";
            $workRel = "space-preview/work/{$space->id}/{$hash}_500.jpg";

            $okPub = $this->ai->prepareWorkImage($file->getRealPath(), Storage::disk('public')->path($publicRel), 1280);
            $okWork = $this->ai->prepareWorkImage($file->getRealPath(), Storage::disk('local')->path($workRel), 500);

            if (! $okPub || ! $okWork) {
                return response()->json(['message' => 'تعذر معالجة إحدى الصور. جرب صورة أوضح بحجم أصغر.'], 422);
            }

            $saved[] = [
                'path' => $publicRel,
                'work_path' => $workRel,
                'is_primary' => $idx === $primaryIndex,
            ];
        }

        $primary = $saved[$primaryIndex] ?? $saved[0];
        $space->update([
            'original_images' => $saved,
            'primary_image_path' => $primary['path'],
            'primary_work_path' => $primary['work_path'],
        ]);

        return response()->json([
            'space_id' => $space->id,
            'primary_image_url' => '/storage/' . $primary['path'],
            'count' => count($saved),
        ]);
    }

    public function submitSpace(Request $request, int $id)
    {
        $space = SpacePreviewSpace::with('project')->findOrFail($id);
        $project = $space->project;

        if (! $space->primary_work_path) {
            return response()->json(['message' => 'يرجى رفع صورة واحدة على الأقل للمكان أولاً.'], 422);
        }

        $existing = $space->latestConcept;
        if ($existing && in_array($existing->status, ['queued', 'processing', 'generated', 'approved'], true)) {
            return response()->json([
                'concept_id' => $existing->id,
                'status' => $existing->status,
                'project_uuid' => $project->uuid,
            ]);
        }

        if ($request->has('answers') && is_array($request->answers)) {
            $space->answers = $request->answers;
            $space->save();
        }

        $preferredIds = $request->input('preferred_product_ids', []);
        if (! is_array($preferredIds)) {
            $preferredIds = [];
        }
        if ($request->integer('preferred_product_id')) {
            $preferredIds[] = $request->integer('preferred_product_id');
        }
        $plan = $this->recommender->recommend(
            $project->place_type,
            $space->room_type,
            $space->answers ?? [],
            $preferredIds
        );

        if (empty($plan)) {
            return response()->json(['message' => 'لا توجد منتجات فيزيائية متاحة حالياً للتوصية.'], 422);
        }

        $concept = SpacePreviewConcept::create([
            'space_id' => $space->id,
            'version_number' => ((int) $space->concepts()->max('version_number')) + 1,
            'generated_image_path' => $space->primary_image_path,
            'preview_image_path' => $space->primary_image_path,
            'model_name' => 'sahl-exact-compositor-v1',
            'preset_version' => $project->preset_version,
            'neurons_estimated' => 0,
            'generation_ms' => 50,
            'status' => 'generated',
        ]);

        foreach ($plan as $item) {
            SpacePreviewPlacement::create([
                'concept_id' => $concept->id,
                'product_id' => $item['product']->id,
                'hotspot_id' => $item['hotspot_id'],
                'x' => $item['x'],
                'y' => $item['y'],
                'w' => $item['w'],
                'h' => $item['h'],
                'transform' => ['rotateY' => 0, 'brightness' => 100, 'shadow' => 55],
                'position_hint' => $item['position_hint'],
                'source' => 'plan',
                'verified' => true,
                'status' => 'active',
                'selected' => true,
                'quantity' => 1,
                'unit_price_egp' => $item['unit_price_egp'],
            ]);
        }

        $space->update(['status' => 'ready']);
        $project->recordStatus('ready', 'Exact interactive wall preview ready');
        $project->save();

        $this->recommender->recalculateProjectTotals($project, 'initial_recommendation');

        return response()->json([
            'concept_id' => $concept->id,
            'status' => 'generated',
            'project_uuid' => $project->uuid,
        ], 201);
    }

    public function showProject(string $uuid)
    {
        $project = SpacePreviewProject::where('uuid', $uuid)
            ->with([
                'spaces.latestConcept.placements.product.images',
                'spaces.latestConcept.placements.variant',
                'bomVersions',
                'ticket:id,title,status',
            ])
            ->firstOrFail();

        return response()->json($this->serializeProject($project));
    }

    public function updatePlacement(Request $request, int $id)
    {
        $placement = SpacePreviewPlacement::with('concept.space.project', 'product')->findOrFail($id);
        $project = $placement->concept->space->project;

        $data = $request->validate([
            'action' => 'nullable|in:remove,restore,move,quantity,transform',
            'quantity' => 'nullable|integer|min:1|max:50',
            'x' => 'nullable|numeric|min:0|max:0.95',
            'y' => 'nullable|numeric|min:0|max:0.95',
            'w' => 'nullable|numeric|min:0.05|max:0.95',
            'h' => 'nullable|numeric|min:0.05|max:0.95',
            'transform' => 'nullable|array',
            'variant_id' => 'nullable|integer',
        ]);

        $action = $data['action'] ?? null;
        if ($action === 'remove') {
            $placement->status = 'removed';
            $placement->selected = false;
            $placement->changed_at = now();
        } elseif ($action === 'restore') {
            $placement->status = 'active';
            $placement->selected = true;
            $placement->changed_at = now();
        } elseif ($action === 'move' || $action === 'transform') {
            if (isset($data['x'])) $placement->x = $data['x'];
            if (isset($data['y'])) $placement->y = $data['y'];
            if (isset($data['w'])) $placement->w = $data['w'];
            if (isset($data['h'])) $placement->h = $data['h'];
            if (isset($data['transform']) && is_array($data['transform'])) {
                $placement->transform = array_merge(is_array($placement->transform) ? $placement->transform : [], $data['transform']);
            }
            $placement->changed_at = now();
        }

        if (isset($data['quantity'])) {
            $placement->quantity = $data['quantity'];
            $placement->changed_at = now();
        }
        if (array_key_exists('variant_id', $data)) {
            $placement->variant_id = $data['variant_id'];
            $placement->changed_at = now();
        }

        $placement->save();
        $this->recommender->recalculateProjectTotals($project, 'placement_' . ($action ?: 'updated'));

        return response()->json($this->serializeProject($project->fresh([
            'spaces.latestConcept.placements.product.images',
            'spaces.latestConcept.placements.variant',
            'bomVersions',
            'ticket:id,title,status',
        ])));
    }

    public function replacePlacement(Request $request, int $id)
    {
        $placement = SpacePreviewPlacement::with('concept.space.project')->findOrFail($id);
        $project = $placement->concept->space->project;

        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
        ]);

        $newProduct = Product::spacePreviewEligible()->with('images', 'variants')->findOrFail($data['product_id']);
        $newPrice = $this->recommender->liveUnitPriceEgp($newProduct);

        $placement->previous_product_id = $placement->product_id;
        $placement->product_id = $newProduct->id;
        $placement->variant_id = null;
        $placement->unit_price_egp = $newPrice;
        $placement->status = 'replaced';
        $placement->selected = true;
        $placement->changed_at = now();
        $placement->save();

        $this->recommender->recalculateProjectTotals($project, 'placement_replaced');

        return response()->json($this->serializeProject($project->fresh([
            'spaces.latestConcept.placements.product.images',
            'spaces.latestConcept.placements.variant',
            'bomVersions',
            'ticket:id,title,status',
        ])));
    }

    public function regenerateConcept(Request $request, string $uuid)
    {
        $project = SpacePreviewProject::where('uuid', $uuid)->with('spaces.latestConcept.placements')->firstOrFail();

        if ($project->regen_used >= $project->regen_limit) {
            return response()->json([
                'message' => 'تم استنفاد الحد المجاني لإعادة التوليد لهذا الطلب. تبقى تعديلاتك محفوظة ويمكن مراجعتها يدوياً مع الفريق.',
                'regen_used' => $project->regen_used,
                'regen_limit' => $project->regen_limit,
            ], 422);
        }

        $targetSpaceId = $request->integer('space_id');
        $space = $targetSpaceId ? $project->spaces->firstWhere('id', $targetSpaceId) : $project->spaces->first();
        $oldConcept = $space?->latestConcept;
        if (! $space || ! $oldConcept) {
            return response()->json(['message' => 'لا يوجد تصميم سابق لإعادة توليده.'], 422);
        }

        $activePlacements = $oldConcept->placements->where('selected', true)->where('status', '!=', 'removed');
        if ($activePlacements->isEmpty()) {
            return response()->json(['message' => 'يرجى إبقاء منتج واحد على الأقل للتوليد.'], 422);
        }

        $newConcept = SpacePreviewConcept::create([
            'space_id' => $space->id,
            'version_number' => ((int) $space->concepts()->max('version_number')) + 1,
            'model_name' => config('space_preview.model', '@cf/black-forest-labs/flux-2-klein-4b'),
            'preset_version' => $project->preset_version,
            'status' => 'queued',
        ]);

        foreach ($activePlacements as $pl) {
            SpacePreviewPlacement::create([
                'concept_id' => $newConcept->id,
                'product_id' => $pl->product_id,
                'variant_id' => $pl->variant_id,
                'hotspot_id' => $pl->hotspot_id,
                'x' => $pl->x,
                'y' => $pl->y,
                'w' => $pl->w,
                'h' => $pl->h,
                'position_hint' => $pl->position_hint,
                'source' => 'plan',
                'verified' => false,
                'status' => 'active',
                'selected' => true,
                'quantity' => $pl->quantity,
                'unit_price_egp' => $pl->unit_price_egp,
            ]);
        }

        $project->increment('regen_used');
        $project->recordStatus('queued', 'Visual regeneration requested');
        $project->save();
        $space->update(['status' => 'queued']);

        GenerateSpacePreviewJob::dispatch($newConcept->id);

        return response()->json([
            'concept_id' => $newConcept->id,
            'status' => 'queued',
            'regen_used' => $project->regen_used,
            'regen_limit' => $project->regen_limit,
        ], 202);
    }

    public function requestQuote(Request $request, string $uuid)
    {
        $project = SpacePreviewProject::where('uuid', $uuid)->firstOrFail();

        $data = $request->validate([
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'required|string|max:40',
            'customer_notes' => 'nullable|string|max:1000',
            'installation_option' => 'required|in:self_install,sahl_install',
            'governorate' => 'nullable|string|max:80',
        ]);

        $project->fill([
            'customer_name' => $data['customer_name'],
            'customer_phone' => $data['customer_phone'],
            'customer_notes' => $data['customer_notes'] ?? null,
            'installation_option' => $data['installation_option'],
            'governorate' => $data['governorate'] ?? 'cairo_giza',
            'installation_status' => $data['installation_option'] === 'sahl_install' ? 'quoted' : 'not_selected',
        ]);
        $project->recordStatus('quoted', 'Customer submitted quote request');
        $project->save();

        $this->recommender->recalculateProjectTotals($project, 'quote_requested');

        try {
            $admins = User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->get();
            foreach ($admins as $admin) {
                Notification::create([
                    'user_id' => $admin->id,
                    'type' => 'space_preview_quote',
                    'title' => 'طلب عرض سعر جديد — معاينة مكان',
                    'body' => "العميل {$project->customer_name} ({$project->customer_phone}) طلب عرض سعر بقيمة {$project->total_egp} ج.م.",
                    'data' => ['project_uuid' => $project->uuid, 'project_id' => $project->id],
                ]);
            }
        } catch (\Throwable $e) {
            // Non-blocking
        }

        return response()->json($this->serializeProject($project->fresh([
            'spaces.latestConcept.placements.product.images',
            'spaces.latestConcept.placements.variant',
            'bomVersions',
            'ticket:id,title,status',
        ])));
    }

    public function createCustomTicket(Request $request, string $uuid)
    {
        $project = SpacePreviewProject::where('uuid', $uuid)
            ->with('spaces.latestConcept.placements.product')
            ->firstOrFail();

        if ($project->ticket_id) {
            $existingTicket = Ticket::find($project->ticket_id);
            if ($existingTicket) {
                return response()->json([
                    'ticket_id' => $existingTicket->id,
                    'already_existed' => true,
                    'message' => 'تم ربط هذا المشروع بتذكرة تصميم مخصص بالفعل.',
                ]);
            }
        }

        $data = $request->validate([
            'notes' => 'nullable|string|max:1500',
            'customer_phone' => 'nullable|string|max:40',
        ]);

        $space = $project->spaces->first();
        $presets = config('space_preview.presets', []);
        $placeLabel = $presets[$project->place_type]['label_ar'] ?? $project->place_type;

        $selectedNames = [];
        if ($space?->latestConcept) {
            foreach ($space->latestConcept->placements->where('selected', true)->where('status', '!=', 'removed') as $pl) {
                $selectedNames[] = ($pl->product->name ?? 'Product') . " (×{$pl->quantity})";
            }
        }

        $ownerId = $request->user()?->id
            ?: User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->value('id')
            ?: User::query()->value('id');

        $desc = "طلب تعديل خاص / تصميم غير موجود بالكتالوج من معاينة المكان (Space Preview #{$project->id})\n"
            . "- نوع المكان: {$placeLabel}\n"
            . ($space ? "- المساحة/الغرفة: {$space->room_type}\n" : '')
            . (! empty($selectedNames) ? "- القطع المختارة حالياً: " . implode('، ', $selectedNames) . "\n" : '')
            . "- إجمالي تقديري حالي: {$project->subtotal_egp} ج.م\n"
            . "- هاتف التواصل: " . ($data['customer_phone'] ?? $project->customer_phone ?? 'غير مذكور') . "\n"
            . (! empty($data['notes']) ? "- ملاحظات العميل: {$data['notes']}\n" : '');

        $ticket = Ticket::create([
            'industor_id' => $ownerId,
            'title' => "تصميم مخصص — {$placeLabel} (#SP-{$project->id})",
            'description' => $desc,
            'status' => 'pending_review',
        ]);

        $project->update(['ticket_id' => $ticket->id]);

        return response()->json([
            'ticket_id' => $ticket->id,
            'already_existed' => false,
            'message' => 'تم إنشاء تذكرة التصميم المخصص بنجاح وربطها بمشروع المعاينة.',
        ], 201);
    }

    public function downloadPackage(string $uuid)
    {
        $project = SpacePreviewProject::where('uuid', $uuid)
            ->with('spaces.latestConcept.placements.product')
            ->firstOrFail();

        if (! $project->deposit_paid_at || ! $project->download_unlocked_at) {
            return response()->json([
                'message' => 'التحميل مغلق قبل تأكيد دفع العربون من إدارة Sahl Space.',
            ], 403);
        }

        $zipPath = sys_get_temp_dir() . "/sahl_space_preview_{$project->id}.zip";
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return response()->json(['message' => 'تعذر إنشاء حزمة التحميل حالياً.'], 500);
        }

        $lines = [];
        $lines[] = "Sahl Space — Space Preview Quote & Package (#{$project->id})";
        $lines[] = "Place Type: {$project->place_type}";
        $lines[] = "Customer: " . ($project->customer_name ?: '-') . " | Phone: " . ($project->customer_phone ?: '-');
        $lines[] = "Deposit Confirmed At: " . $project->deposit_paid_at->toDateTimeString();
        $lines[] = str_repeat('-', 50);

        foreach ($project->spaces as $idx => $sp) {
            $c = $sp->latestConcept;
            if (! $c) continue;
            if ($c->generated_image_path && Storage::disk('local')->exists($c->generated_image_path)) {
                $zip->addFile(Storage::disk('local')->path($c->generated_image_path), "preview_space_" . ($idx + 1) . ".jpg");
            }
            if ($sp->primary_image_path && Storage::disk('public')->exists($sp->primary_image_path)) {
                $zip->addFile(Storage::disk('public')->path($sp->primary_image_path), "original_space_" . ($idx + 1) . ".jpg");
            }
            foreach ($c->placements->where('selected', true)->where('status', '!=', 'removed') as $pl) {
                $dim = $pl->product ? $this->recommender->extractDimensions($pl->product) : '-';
                $lines[] = sprintf(
                    "- %s | Qty: %d | Dim: %s | Unit: %s EGP",
                    $pl->product->name ?? 'Product',
                    $pl->quantity,
                    $dim,
                    $pl->unit_price_egp
                );
            }
        }

        $lines[] = str_repeat('-', 50);
        $lines[] = "Products Subtotal: {$project->subtotal_egp} EGP";
        $lines[] = "Installation ({$project->installation_option}): {$project->installation_price} EGP";
        $lines[] = "Shipping: " . ($project->shipping_price !== null ? "{$project->shipping_price} EGP" : "TBD");
        $lines[] = "Total: {$project->total_egp} EGP";
        $lines[] = "Note: Final dimensions and colors are confirmed during human production verification.";

        $zip->addFromString('Sahl_Quote_BOM.txt', implode("\n", $lines));
        $zip->close();

        $project->increment('download_count');
        $project->update(['last_downloaded_at' => now()]);

        return response()->download($zipPath, "Sahl-Space-Preview-{$project->id}.zip")->deleteFileAfterSend(true);
    }

    public function deleteProjectData(string $uuid)
    {
        $project = SpacePreviewProject::where('uuid', $uuid)->with('spaces.concepts')->firstOrFail();

        if ($project->deposit_paid_at) {
            return response()->json(['message' => 'لا يمكن حذف بيانات مشروع مؤكد بعربون مباشرة؛ يرجى التواصل مع الإدارة.'], 422);
        }

        foreach ($project->spaces as $sp) {
            if ($sp->primary_image_path) Storage::disk('public')->delete($sp->primary_image_path);
            if ($sp->primary_work_path) Storage::disk('local')->delete($sp->primary_work_path);
            foreach ((array) $sp->original_images as $img) {
                if (! empty($img['path'])) Storage::disk('public')->delete($img['path']);
                if (! empty($img['work_path'])) Storage::disk('local')->delete($img['work_path']);
            }
            foreach ($sp->concepts as $c) {
                if ($c->generated_image_path) Storage::disk('local')->delete($c->generated_image_path);
                if ($c->preview_image_path) Storage::disk('public')->delete($c->preview_image_path);
            }
        }

        $project->delete();

        return response()->json(['message' => 'تم حذف صورك وبيانات مشروع المعاينة نهائياً بنجاح.']);
    }

    public function adminIndex(Request $request)
    {
        $query = SpacePreviewProject::with([
            'spaces.latestConcept.placements.product.images',
            'ticket:id,title,status',
        ])->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('place_type')) {
            $query->where('place_type', $request->place_type);
        }

        $projects = $query->paginate(20);
        $quota = $this->ai->getTodayQuota();

        return response()->json([
            'projects' => $projects->through(fn ($p) => $this->serializeProject($p)),
            'quota' => $quota,
            'settings' => $this->getAllSettings(),
        ]);
    }

    public function adminUpdateHotspots(Request $request, int $id)
    {
        $concept = SpacePreviewConcept::with('space.project')->findOrFail($id);
        $data = $request->validate([
            'hotspots' => 'required|array',
            'hotspots.*.id' => 'nullable|integer',
            'hotspots.*.product_id' => 'required|integer|exists:products,id',
            'hotspots.*.x' => 'required|numeric|min:0|max:0.95',
            'hotspots.*.y' => 'required|numeric|min:0|max:0.95',
            'hotspots.*.w' => 'required|numeric|min:0.05|max:0.95',
            'hotspots.*.h' => 'required|numeric|min:0.05|max:0.95',
            'hotspots.*.quantity' => 'nullable|integer|min:1|max:50',
            'hotspots.*.selected' => 'nullable|boolean',
        ]);

        $keptIds = [];
        foreach ($data['hotspots'] as $idx => $hs) {
            $prod = Product::findOrFail($hs['product_id']);
            $price = $this->recommender->liveUnitPriceEgp($prod);

            if (! empty($hs['id'])) {
                $pl = SpacePreviewPlacement::where('concept_id', $concept->id)->find($hs['id']);
                if ($pl) {
                    $pl->update([
                        'product_id' => $prod->id,
                        'x' => $hs['x'],
                        'y' => $hs['y'],
                        'w' => $hs['w'],
                        'h' => $hs['h'],
                        'quantity' => $hs['quantity'] ?? $pl->quantity,
                        'selected' => $hs['selected'] ?? true,
                        'unit_price_egp' => $price,
                        'source' => 'manual',
                        'verified' => true,
                        'status' => ($hs['selected'] ?? true) ? 'active' : 'removed',
                        'changed_at' => now(),
                    ]);
                    $keptIds[] = $pl->id;
                    continue;
                }
            }

            $created = SpacePreviewPlacement::create([
                'concept_id' => $concept->id,
                'product_id' => $prod->id,
                'hotspot_id' => 'h' . ($idx + 1),
                'x' => $hs['x'],
                'y' => $hs['y'],
                'w' => $hs['w'],
                'h' => $hs['h'],
                'quantity' => $hs['quantity'] ?? 1,
                'selected' => $hs['selected'] ?? true,
                'unit_price_egp' => $price,
                'source' => 'manual',
                'verified' => true,
                'status' => 'active',
            ]);
            $keptIds[] = $created->id;
        }

        SpacePreviewPlacement::where('concept_id', $concept->id)
            ->whereNotIn('id', $keptIds)
            ->update(['status' => 'removed', 'selected' => false, 'changed_at' => now()]);

        $project = $concept->space->project;
        $this->recommender->recalculateProjectTotals($project, 'admin_hotspots_updated');

        return response()->json($this->serializeProject($project->fresh([
            'spaces.latestConcept.placements.product.images',
            'spaces.latestConcept.placements.variant',
            'bomVersions',
            'ticket:id,title,status',
        ])));
    }

    public function adminApproveConcept(Request $request, int $id)
    {
        $concept = SpacePreviewConcept::with('space.project')->findOrFail($id);
        $concept->update([
            'status' => 'approved',
            'admin_notes' => $request->input('admin_notes', $concept->admin_notes),
            'approved_by' => $request->user()?->id,
            'approved_at' => now(),
        ]);
        $concept->placements()->update(['verified' => true]);

        $project = $concept->space->project;
        $project->recordStatus('ready', 'Concept approved by Admin');
        $project->save();

        return response()->json(['message' => 'تم اعتماد المعاينة بنجاح.', 'status' => 'approved']);
    }

    public function adminRejectConcept(Request $request, int $id)
    {
        $concept = SpacePreviewConcept::with('space.project')->findOrFail($id);
        $reason = (string) $request->input('reason', 'Rejected by admin');
        $concept->update([
            'status' => 'rejected',
            'admin_notes' => $reason,
        ]);
        $project = $concept->space->project;
        $project->recordStatus('rejected', $reason);
        $project->save();

        return response()->json(['message' => 'تم رفض المعاينة.', 'status' => 'rejected']);
    }

    public function adminUpdateQuote(Request $request, int $id)
    {
        $project = SpacePreviewProject::findOrFail($id);
        $data = $request->validate([
            'installation_option' => 'sometimes|in:self_install,sahl_install',
            'installation_price' => 'nullable|numeric|min:0',
            'installation_status' => 'sometimes|in:not_selected,quoted,confirmed,scheduled,completed,cancelled',
            'shipping_price' => 'nullable|numeric|min:0',
        ]);

        $project->fill($data);
        $project->save();
        $this->recommender->recalculateProjectTotals($project, 'admin_quote_updated');

        return response()->json($this->serializeProject($project->fresh([
            'spaces.latestConcept.placements.product.images',
            'spaces.latestConcept.placements.variant',
            'bomVersions',
            'ticket:id,title,status',
        ])));
    }

    public function adminConfirmDeposit(Request $request, int $id)
    {
        $project = SpacePreviewProject::findOrFail($id);
        $source = (string) $request->input('deposit_source', 'Admin manual confirmation');

        $project->deposit_paid_at = now();
        $project->deposit_confirmed_by = $request->user()?->id;
        $project->deposit_source = $source;
        $project->download_unlocked_at = now();
        $project->recordStatus('download_unlocked', "Deposit confirmed ({$source}) — download unlocked");
        $project->save();

        $this->recommender->recalculateProjectTotals($project, 'deposit_confirmed');

        return response()->json([
            'message' => 'تم تأكيد العربون وفتح التحميل للعميل بنجاح.',
            'project' => $this->serializeProject($project->fresh(['spaces.latestConcept.placements.product.images', 'bomVersions', 'ticket:id,title,status'])),
        ]);
    }

    public function adminRevokeDeposit(Request $request, int $id)
    {
        $project = SpacePreviewProject::findOrFail($id);
        $reason = (string) $request->input('reason', 'Deposit revoked/refunded by Admin');

        $project->deposit_paid_at = null;
        $project->download_unlocked_at = null;
        $project->recordStatus('quoted', $reason);
        $project->save();

        return response()->json([
            'message' => 'تم إلغاء تأكيد العربون وإعادة قفل التحميل.',
            'project' => $this->serializeProject($project->fresh(['spaces.latestConcept.placements.product.images', 'bomVersions', 'ticket:id,title,status'])),
        ]);
    }

    public function adminGetSettings()
    {
        return response()->json($this->getAllSettings());
    }

    public function adminUpdateSettings(Request $request)
    {
        $data = $request->validate([
            'retention_originals_days' => 'sometimes|integer|min:1|max:90',
            'retention_previews_days' => 'sometimes|integer|min:1|max:180',
            'retention_data_days' => 'sometimes|integer|min:7|max:365',
            'free_regen_limit' => 'sometimes|integer|min:0|max:10',
            'daily_neurons_limit' => 'sometimes|integer|min:500|max:9800',
            'installation_rules' => 'sometimes|array',
        ]);

        foreach ($data as $k => $v) {
            SpacePreviewSetting::setVal($k, $v);
        }

        return response()->json($this->getAllSettings());
    }

    public function addPlacementToConcept(Request $request, int $id)
    {
        $concept = SpacePreviewConcept::with('space.project', 'placements')->findOrFail($id);
        $project = $concept->space->project;
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
        ]);

        $prod = Product::spacePreviewEligible()->with('images', 'variants')->findOrFail($data['product_id']);
        $count = $concept->placements->where('selected', true)->where('status', '!=', 'removed')->count();
        $offset = min(0.20, $count * 0.08);

        SpacePreviewPlacement::create([
            'concept_id' => $concept->id,
            'product_id' => $prod->id,
            'hotspot_id' => 'h' . ($concept->placements->count() + 1),
            'x' => round(min(0.60, 0.25 + $offset), 4),
            'y' => round(min(0.45, 0.20 + ($offset * 0.5)), 4),
            'w' => 0.28,
            'h' => 0.28,
            'transform' => ['rotateY' => 0, 'brightness' => 100, 'shadow' => 55],
            'source' => 'manual',
            'verified' => true,
            'status' => 'active',
            'selected' => true,
            'quantity' => 1,
            'unit_price_egp' => $this->recommender->liveUnitPriceEgp($prod),
        ]);

        $this->recommender->recalculateProjectTotals($project, 'placement_added');

        return response()->json($this->serializeProject($project->fresh([
            'spaces.latestConcept.placements.product.images',
            'spaces.latestConcept.placements.variant',
            'bomVersions',
            'ticket:id,title,status',
        ])), 201);
    }

    public function adminSaveProductCutout(Request $request, int $id)
    {
        $product = Product::with('images')->findOrFail($id);
        $cutoutRel = "space-preview/cutouts/product_{$product->id}.png";
        $destFull = Storage::disk('public')->path($cutoutRel);
        @mkdir(dirname($destFull), 0775, true);

        if ($request->hasFile('cutout_file')) {
            $request->validate(['cutout_file' => 'required|file|mimes:png,webp,jpg,jpeg|max:8192']);
            $file = $request->file('cutout_file');
            $info = @getimagesize($file->getRealPath());
            if (! $info) return response()->json(['message' => 'صورة غير صالحة.'], 422);
            $src = match ($info['mime'] ?? '') {
                'image/png' => @imagecreatefrompng($file->getRealPath()),
                'image/webp' => @imagecreatefromwebp($file->getRealPath()),
                'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($file->getRealPath()),
                default => false,
            };
            if (! $src) return response()->json(['message' => 'تعذر قراءة الصورة.'], 422);
            imagesavealpha($src, true);
            imagepng($src, $destFull, 6);
            imagedestroy($src);
        } else {
            $data = $request->validate([
                'image_path' => 'required|string',
                'x' => 'required|numeric|min:0|max:0.98',
                'y' => 'required|numeric|min:0|max:0.98',
                'w' => 'required|numeric|min:0.02|max:1',
                'h' => 'required|numeric|min:0.02|max:1',
            ]);
            $srcFull = Storage::disk('public')->path(ltrim($data['image_path'], '/'));
            if (! is_file($srcFull)) return response()->json(['message' => 'الصورة الأصلية غير موجودة.'], 404);
            $info = @getimagesize($srcFull);
            $src = match ($info['mime'] ?? '') {
                'image/png' => @imagecreatefrompng($srcFull),
                'image/webp' => @imagecreatefromwebp($srcFull),
                'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($srcFull),
                default => false,
            };
            if (! $src) return response()->json(['message' => 'تعذر فتح الصورة.'], 422);
            $sw = imagesx($src);
            $sh = imagesy($src);
            $cx = (int) round($data['x'] * $sw);
            $cy = (int) round($data['y'] * $sh);
            $cw = max(20, min($sw - $cx, (int) round($data['w'] * $sw)));
            $ch = max(20, min($sh - $cy, (int) round($data['h'] * $sh)));
            $dst = imagecreatetruecolor($cw, $ch);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $cw, $ch, $cw, $ch);
            imagepng($dst, $destFull, 6);
            imagedestroy($src);
            imagedestroy($dst);
        }

        $meta = is_array($product->space_preview_meta) ? $product->space_preview_meta : [];
        $meta['cutout_path'] = $cutoutRel;
        $product->update(['space_preview_meta' => $meta]);

        return response()->json([
            'message' => 'تم حفظ قص التابلوه بنجاح!',
            'cutout_url' => '/storage/' . $cutoutRel . '?v=' . time(),
        ]);
    }

    private function getAllSettings(): array
    {
        $defs = config('space_preview.defaults', []);
        return [
            'retention_originals_days' => (int) SpacePreviewSetting::getVal('retention_originals_days', $defs['retention_originals_days'] ?? 7),
            'retention_previews_days' => (int) SpacePreviewSetting::getVal('retention_previews_days', $defs['retention_previews_days'] ?? 30),
            'retention_data_days' => (int) SpacePreviewSetting::getVal('retention_data_days', $defs['retention_data_days'] ?? 90),
            'free_regen_limit' => (int) SpacePreviewSetting::getVal('free_regen_limit', $defs['free_regen_limit'] ?? 2),
            'daily_neurons_limit' => (int) SpacePreviewSetting::getVal('daily_neurons_limit', $defs['daily_neurons_limit'] ?? 9000),
            'installation_rules' => SpacePreviewSetting::getVal('installation_rules', $defs['installation_rules'] ?? []),
        ];
    }

    private function serializeProject(SpacePreviewProject $project): array
    {
        $spaces = $project->spaces->map(function (SpacePreviewSpace $sp) {
            $c = $sp->latestConcept;
            return [
                'id' => $sp->id,
                'room_type' => $sp->room_type,
                'input_mode' => $sp->input_mode,
                'status' => $sp->status,
                'answers' => $sp->answers ?? [],
                'primary_image_url' => $sp->primary_image_path ? '/storage/' . $sp->primary_image_path : null,
                'concept' => $c ? [
                    'id' => $c->id,
                    'version_number' => $c->version_number,
                    'status' => $c->status,
                    'preview_image_url' => $c->preview_image_path ? '/storage/' . $c->preview_image_path : null,
                    'model_name' => $c->model_name,
                    'neurons_estimated' => $c->neurons_estimated,
                    'generation_ms' => $c->generation_ms,
                    'admin_notes' => $c->admin_notes,
                    'error_message' => $c->error_message,
                    'approved_at' => $c->approved_at,
                    'placements' => $c->placements->map(function (SpacePreviewPlacement $pl) {
                        $prod = $pl->product;
                        $livePrice = $prod ? $this->recommender->liveUnitPriceEgp($prod, $pl->variant) : (float) $pl->unit_price_egp;
                        return [
                            'id' => $pl->id,
                            'hotspot_id' => $pl->hotspot_id,
                            'product_id' => $pl->product_id,
                            'variant_id' => $pl->variant_id,
                            'x' => (float) $pl->x,
                            'y' => (float) $pl->y,
                            'w' => (float) $pl->w,
                            'h' => (float) $pl->h,
                            'transform' => array_merge(['rotateY' => 0, 'brightness' => 100, 'shadow' => 55], is_array($pl->transform) ? $pl->transform : []),
                            'source' => $pl->source,
                            'verified' => (bool) $pl->verified,
                            'status' => $pl->status,
                            'selected' => (bool) $pl->selected,
                            'quantity' => (int) $pl->quantity,
                            'unit_price_egp' => $livePrice,
                            'line_total_egp' => ($pl->selected && $pl->status !== 'removed') ? round($livePrice * max(1, (int) $pl->quantity), 2) : 0.0,
                            'product' => $prod ? [
                                'id' => $prod->id,
                                'name' => $prod->name,
                                'slug' => $prod->slug,
                                'material' => $prod->material ?: 'wood',
                                'manufacturing_method' => $prod->manufacturing_method ?: 'cnc',
                                'dimensions' => $this->recommender->extractDimensions($prod),
                                'image_url' => $this->productCutoutInfo($prod)['image_url'],
                                'cutout_url' => $this->productCutoutInfo($prod)['cutout_url'],
                                'has_clean_cutout' => $this->productCutoutInfo($prod)['has_clean_cutout'],
                            ] : null,
                        ];
                    })->values(),
                ] : null,
            ];
        })->values();

        return [
            'id' => $project->id,
            'uuid' => $project->uuid,
            'place_type' => $project->place_type,
            'preset_version' => $project->preset_version,
            'custom_place_description' => $project->custom_place_description,
            'status' => $project->status,
            'customer_name' => $project->customer_name,
            'customer_phone' => $project->customer_phone,
            'customer_notes' => $project->customer_notes,
            'installation_option' => $project->installation_option,
            'installation_price' => (float) $project->installation_price,
            'installation_status' => $project->installation_status,
            'governorate' => $project->governorate,
            'shipping_price' => $project->shipping_price !== null ? (float) $project->shipping_price : null,
            'subtotal_egp' => (float) $project->subtotal_egp,
            'total_egp' => (float) $project->total_egp,
            'deposit_paid' => (bool) $project->deposit_paid_at,
            'deposit_paid_at' => $project->deposit_paid_at,
            'deposit_source' => $project->deposit_source,
            'download_unlocked' => (bool) ($project->deposit_paid_at && $project->download_unlocked_at),
            'download_count' => (int) $project->download_count,
            'ticket_id' => $project->ticket_id,
            'ticket' => $project->ticket,
            'regen_used' => (int) $project->regen_used,
            'regen_limit' => (int) $project->regen_limit,
            'created_at' => $project->created_at,
            'spaces' => $spaces,
        ];
    }
}
