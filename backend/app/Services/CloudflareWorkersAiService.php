<?php

namespace App\Services;

use App\Models\SpacePreviewConcept;
use App\Models\SpacePreviewDailyQuota;
use App\Models\SpacePreviewSetting;
use Illuminate\Support\Facades\Storage;

class CloudflareWorkersAiService
{
    public const ESTIMATED_NEURONS_PER_EDIT = 65;

    public function getTodayQuota(): SpacePreviewDailyQuota
    {
        $limit = (int) SpacePreviewSetting::getVal('daily_neurons_limit', config('space_preview.defaults.daily_neurons_limit', 9000));
        return SpacePreviewDailyQuota::firstOrCreate(
            ['quota_date' => now()->utc()->toDateString()],
            ['neurons_used' => 0, 'neurons_limit' => $limit, 'requests_count' => 0]
        );
    }

    public function hasQuotaAvailable(): bool
    {
        $q = $this->getTodayQuota();
        return ($q->neurons_used + self::ESTIMATED_NEURONS_PER_EDIT) <= $q->neurons_limit;
    }

    public function prepareWorkImage(string $sourceFullPath, string $destFullPath, int $maxDim = 500): bool
    {
        if (! is_file($sourceFullPath)) {
            return false;
        }
        $info = @getimagesize($sourceFullPath);
        if (! $info) {
            return false;
        }
        $mime = $info['mime'] ?? '';
        $src = match ($mime) {
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($sourceFullPath),
            'image/png' => @imagecreatefrompng($sourceFullPath),
            'image/webp' => @imagecreatefromwebp($sourceFullPath),
            default => false,
        };
        if (! $src) {
            return false;
        }

        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($sourceFullPath);
            $orientation = $exif['Orientation'] ?? 1;
            $src = match ($orientation) {
                3 => imagerotate($src, 180, 0),
                6 => imagerotate($src, -90, 0),
                8 => imagerotate($src, 90, 0),
                default => $src,
            };
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min($maxDim / max(1, $w), $maxDim / max(1, $h), 1.0);
        $nw = max(64, (int) round($w * $scale));
        $nh = max(64, (int) round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        @mkdir(dirname($destFullPath), 0775, true);
        $ok = imagejpeg($dst, $destFullPath, 88);
        imagedestroy($src);
        imagedestroy($dst);
        return $ok;
    }

    /**
     * Crop center 72% of lifestyle product reference images to strip distracting room windows/furniture
     * while preserving the product artwork itself cleanly for the AI.
     */
    public function prepareProductRefImage(string $sourceFullPath, string $destFullPath, bool $hasCleanRef = false): bool
    {
        if ($hasCleanRef) {
            return $this->prepareWorkImage($sourceFullPath, $destFullPath, 500);
        }
        if (! is_file($sourceFullPath)) return false;
        $info = @getimagesize($sourceFullPath);
        if (! $info) return false;
        $mime = $info['mime'] ?? '';
        $src = match ($mime) {
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($sourceFullPath),
            'image/png' => @imagecreatefrompng($sourceFullPath),
            'image/webp' => @imagecreatefromwebp($sourceFullPath),
            default => false,
        };
        if (! $src) return false;

        $w = imagesx($src);
        $h = imagesy($src);
        // Gentle center-upper crop (where wall art sits in Sahl lifestyle photos) to exclude side windows & lower sofas
        $cw = (int) round($w * 0.78);
        $ch = (int) round($h * 0.72);
        $cx = (int) round(($w - $cw) / 2);
        $cy = (int) round(($h - $ch) * 0.30);

        $scale = min(500 / max(1, $cw), 500 / max(1, $ch), 1.0);
        $nw = max(64, (int) round($cw * $scale));
        $nh = max(64, (int) round($ch * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $nw, $nh, $cw, $ch);
        @mkdir(dirname($destFullPath), 0775, true);
        $ok = imagejpeg($dst, $destFullPath, 90);
        imagedestroy($src);
        imagedestroy($dst);
        return $ok;
    }

    /**
     * Pick output dimensions (multiples of 64) that closely match the uploaded room photo's aspect ratio
     * so the Before/After slider aligns 100% pixel-for-pixel.
     */
    public function computeOutputDimensions(string $roomPath): array
    {
        $info = @getimagesize($roomPath);
        if (! $info || empty($info[0]) || empty($info[1])) {
            return [768, 576];
        }
        $ratio = $info[0] / max(1, $info[1]);
        if ($ratio >= 1.25) {
            return [768, 576]; // 4:3 landscape
        }
        if ($ratio <= 0.82) {
            return [576, 768]; // 3:4 portrait
        }
        return [640, 640]; // 1:1 square
    }

    /**
     * Resize an image with center-crop to exact target (W x H) so Before & After match pixel-for-pixel.
     */
    public function resizeExactCover(string $srcPath, string $destPath, int $tw, int $th): bool
    {
        $info = @getimagesize($srcPath);
        if (! $info) return false;
        $src = match ($info['mime'] ?? '') {
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($srcPath),
            'image/png' => @imagecreatefrompng($srcPath),
            'image/webp' => @imagecreatefromwebp($srcPath),
            default => false,
        };
        if (! $src) return false;

        $sw = imagesx($src);
        $sh = imagesy($src);
        $srcRatio = $sw / max(1, $sh);
        $dstRatio = $tw / max(1, $th);

        if ($srcRatio > $dstRatio) {
            $ch = $sh;
            $cw = (int) round($sh * $dstRatio);
            $cx = (int) round(($sw - $cw) / 2);
            $cy = 0;
        } else {
            $cw = $sw;
            $ch = (int) round($sw / $dstRatio);
            $cx = 0;
            $cy = (int) round(($sh - $ch) / 2);
        }

        $dst = imagecreatetruecolor($tw, $th);
        imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $tw, $th, $cw, $ch);
        @mkdir(dirname($destPath), 0775, true);
        $ok = imagejpeg($dst, $destPath, 88);
        imagedestroy($src);
        imagedestroy($dst);
        return $ok;
    }

    /**
     * Zero-cost PHP GD Before-vs-After Pixel-Diff Bounding Box Auto-Detector.
     * Finds the exact normalized (x, y, w, h) where the AI actually placed the Sahl product(s) on the wall!
     */
    public function detectChangedBoundingBoxes(string $beforePath, string $afterPath, int $expectedCount = 1): array
    {
        $b = @imagecreatefromjpeg($beforePath);
        $a = @imagecreatefromjpeg($afterPath);
        if (! $b || ! $a) {
            if ($b) imagedestroy($b);
            if ($a) imagedestroy($a);
            return [];
        }

        $gw = 96;
        $gh = 72;
        $bg = imagecreatetruecolor($gw, $gh);
        $ag = imagecreatetruecolor($gw, $gh);
        imagecopyresampled($bg, $b, 0, 0, 0, 0, $gw, $gh, imagesx($b), imagesy($b));
        imagecopyresampled($ag, $a, 0, 0, 0, 0, $gw, $gh, imagesx($a), imagesy($a));
        imagedestroy($b);
        imagedestroy($a);

        // Compute per-cell L1 RGB difference (ignore 5% outer border noise)
        $diff = [];
        $allVals = [];
        $mx = (int) round($gw * 0.05);
        $my = (int) round($gh * 0.05);

        for ($y = $my; $y < $gh - $my; $y++) {
            for ($x = $mx; $x < $gw - $mx; $x++) {
                $c1 = imagecolorat($bg, $x, $y);
                $c2 = imagecolorat($ag, $x, $y);
                $d = abs((($c1 >> 16) & 255) - (($c2 >> 16) & 255))
                   + abs((($c1 >> 8) & 255) - (($c2 >> 8) & 255))
                   + abs(($c1 & 255) - ($c2 & 255));
                $diff[$y][$x] = $d;
                $allVals[] = $d;
            }
        }
        imagedestroy($bg);
        imagedestroy($ag);

        if (empty($allVals)) return [];
        sort($allVals);
        $p88 = $allVals[(int) floor(count($allVals) * 0.88)] ?? 90;
        $thresh = max(75, $p88);

        $extractBox = function (int $xStart, int $xEnd) use ($diff, $my, $gh, $gw, $thresh) {
            $minX = $gw; $maxX = 0; $minY = $gh; $maxY = 0; $hits = 0;
            for ($y = $my; $y < $gh - $my; $y++) {
                for ($x = $xStart; $x < $xEnd; $x++) {
                    if (($diff[$y][$x] ?? 0) >= $thresh) {
                        // Require at least 1 neighbor above 80% threshold to ignore isolated speckles
                        $n1 = ($diff[$y][$x + 1] ?? 0) >= $thresh * 0.8;
                        $n2 = ($diff[$y + 1][$x] ?? 0) >= $thresh * 0.8;
                        $n3 = ($diff[$y][$x - 1] ?? 0) >= $thresh * 0.8;
                        $n4 = ($diff[$y - 1][$x] ?? 0) >= $thresh * 0.8;
                        if ($n1 || $n2 || $n3 || $n4) {
                            $minX = min($minX, $x);
                            $maxX = max($maxX, $x);
                            $minY = min($minY, $y);
                            $maxY = max($maxY, $y);
                            $hits++;
                        }
                    }
                }
            }
            if ($hits < 12 || $maxX <= $minX || $maxY <= $minY) {
                return null;
            }
            $nx = max(0.02, round(($minX - 1) / $gw, 4));
            $ny = max(0.02, round(($minY - 1) / $gh, 4));
            $nw = min(0.88, max(0.10, round(($maxX - $minX + 3) / $gw, 4)));
            $nh = min(0.85, max(0.10, round(($maxY - $minY + 3) / $gh, 4)));
            // Sanity check: if box covers > 72% of entire photo, the AI shifted global lighting — skip snapping
            if (($nw * $nh) > 0.65) {
                return null;
            }
            return ['x' => $nx, 'y' => $ny, 'w' => $nw, 'h' => $nh];
        };

        if ($expectedCount >= 2) {
            $mid = (int) floor($gw / 2);
            $b1 = $extractBox($mx, $mid);
            $b2 = $extractBox($mid, $gw - $mx);
            $boxes = [];
            if ($b1) $boxes[] = $b1;
            if ($b2) $boxes[] = $b2;
            return $boxes;
        }

        $single = $extractBox($mx, $gw - $mx);
        return $single ? [$single] : [];
    }

    public function buildPrompt(string $placeType, string $roomType, array $answers, array $placements): string
    {
        $presets = config('space_preview.presets', []);
        $preset = $presets[$placeType] ?? $presets['custom'];
        $recommender = app(SpacePreviewRecommendationService::class);

        $wallWidthCm = $recommender->wallWidthCmFromAnswer($answers);
        $customDesc = trim((string) ($answers['custom_description'] ?? ''));

        $productLines = [];
        foreach ($placements as $idx => $pl) {
            $imgNum = $idx + 1;
            $dims = $pl->product ? $recommender->extractDimensionsCm($pl->product) : ['w' => 60, 'h' => 60];
            $pctW = max(16, min(46, (int) round(($dims['w'] / max(180, $wallWidthCm)) * 100)));
            $side = count($placements) > 1
                ? ($idx === 0 ? 'on the left-center of the main wall' : 'on the right-center of the main wall')
                : 'centered at eye level on the main unobstructed wall';
            $productLines[] = "the EXACT complete wall art piece (or full multi-panel set if image {$imgNum} shows multiple panels) from image {$imgNum} — reproduce its exact artwork, exact shapes, exact cutouts, exact frame and exact colors pixel-faithfully without redesigning or changing a single detail, mounted flat {$side} at realistic physical scale ({$dims['w']}cm wide by {$dims['h']}cm tall, occupying ~{$pctW}% of wall width)";
        }
        $productsText = implode('; AND ', $productLines);

        return "Strict photorealistic interior photo edit of image 0. "
            . "RULE 1: Keep 100% of image 0's room architecture, wall paint, windows, ceiling, floor, plants, tables, chairs, lighting and camera angle completely unchanged. "
            . "RULE 2: Extract ONLY the wall-mounted artwork itself from image 1 (and image 2 if provided). Completely IGNORE the background wall, windows, benches, sofas, or furniture shown in image 1/2. "
            . "RULE 3: Copy the exact artwork from image 1/2 with 100% visual fidelity — do NOT invent, reinterpret, or alter the design pattern. "
            . "RULE 4: Respect true real-world physical scale (wall width ~{$wallWidthCm}cm, standard ceiling ~280cm) relative to the furniture in image 0. Do NOT oversize the artwork. "
            . ($customDesc !== '' ? "Room context: {$customDesc}. " : '')
            . "Mount ONLY: {$productsText}. "
            . "Add only a soft natural drop shadow behind the artwork matching image 0's light direction. No extra furniture, no invented windows, no logos, no people. "
            . "Avoid: {$preset['negative_words']}.";
    }

    public function generateForConcept(SpacePreviewConcept $concept): array
    {
        $acc = (string) env('CLOUDFLARE_ACCOUNT_ID', '');
        $tok = (string) env('CLOUDFLARE_API_TOKEN', '');
        if ($acc === '' || $tok === '') {
            return ['status' => 'failed', 'error' => 'Cloudflare Workers AI credentials are not configured on server.'];
        }

        if (! $this->hasQuotaAvailable()) {
            return ['status' => 'quota_wait', 'error' => 'Daily free generation quota reached. Request queued safely.'];
        }

        $space = $concept->space;
        $project = $space->project;
        $placements = $concept->placements()->with('product.images')->where('selected', true)->where('status', '!=', 'removed')->take(2)->get();

        if (! $space->primary_work_path || $placements->isEmpty()) {
            return ['status' => 'failed', 'error' => 'Missing room image or product placements.'];
        }

        $roomWorkFull = Storage::disk('local')->path($space->primary_work_path);
        $roomPubFull = $space->primary_image_path ? Storage::disk('public')->path($space->primary_image_path) : $roomWorkFull;
        if (! is_file($roomWorkFull)) {
            return ['status' => 'failed', 'error' => 'Room work image file not found.'];
        }

        // Dynamic aspect ratio matching customer's photo
        [$outW, $outH] = $this->computeOutputDimensions($roomPubFull);

        // Normalize room input & Before display image to the EXACT same aspect ratio
        $alignedBeforeRel = "space-preview/previews/{$concept->id}_before.jpg";
        $alignedBeforeFull = Storage::disk('public')->path($alignedBeforeRel);
        $this->resizeExactCover($roomPubFull, $alignedBeforeFull, $outW, $outH);

        $alignedWorkTmp = sys_get_temp_dir() . "/sahl_room_work_{$concept->id}.jpg";
        $workW = (int) round($outW * 0.65);
        $workH = (int) round($outH * 0.65);
        $this->resizeExactCover($roomPubFull, $alignedWorkTmp, $workW, $workH);

        $prompt = $this->buildPrompt($project->place_type, $space->room_type, $space->answers ?? [], $placements->all());
        $model = config('space_preview.model', '@cf/black-forest-labs/flux-2-klein-9b');
        $url = "https://api.cloudflare.com/client/v4/accounts/{$acc}/ai/run/{$model}";

        $postFields = [
            'prompt' => $prompt,
            'width' => (string) $outW,
            'height' => (string) $outH,
            'input_image_0' => new \CURLFile($alignedWorkTmp, 'image/jpeg', 'room.jpg'),
        ];

        $tmpFiles = [$alignedWorkTmp];
        foreach ($placements as $idx => $pl) {
            $meta = is_array($pl->product->space_preview_meta) ? $pl->product->space_preview_meta : [];
            $imgRel = $meta['reference_image_path'] ?? null;
            if (! $imgRel && $pl->product->images->count() > 0) {
                // Pick the highest-resolution image in the product's gallery (avoid tiny thumbnails!)
                $bestRel = null;
                $bestArea = -1;
                foreach ($pl->product->images as $img) {
                    $full = Storage::disk('public')->path($img->image_url);
                    $sz = @getimagesize($full);
                    $area = $sz ? ($sz[0] * $sz[1]) : 0;
                    if ($area > $bestArea) {
                        $bestArea = $area;
                        $bestRel = $img->image_url;
                    }
                }
                $imgRel = $bestRel ?: $pl->product->images->first()->image_url;
            }
            if (! $imgRel) continue;
            $srcPath = Storage::disk('public')->path($imgRel);
            $tmpRef = sys_get_temp_dir() . "/sahl_ref_{$concept->id}_{$pl->product_id}.jpg";
            if ($this->prepareWorkImage($srcPath, $tmpRef, 512)) {
                $tmpFiles[] = $tmpRef;
                $postFields['input_image_' . ($idx + 1)] = new \CURLFile($tmpRef, 'image/jpeg', "prod_{$pl->product_id}.jpg");
            }
        }

        $t0 = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$tok}"],
            CURLOPT_POSTFIELDS => $postFields,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        $elapsedMs = (int) round((microtime(true) - $t0) * 1000);

        foreach ($tmpFiles as $tf) {
            @unlink($tf);
        }

        if ($curlErr || $httpCode === 429) {
            return [
                'status' => $httpCode === 429 ? 'quota_wait' : 'failed',
                'error' => $curlErr ?: 'Cloudflare rate/quota limit reached (HTTP 429).',
                'prompt' => $prompt,
                'ms' => $elapsedMs,
            ];
        }

        $decoded = json_decode((string) $resp, true);
        $b64 = $decoded['result']['image'] ?? null;
        if ($httpCode !== 200 || ! $b64) {
            return [
                'status' => 'failed',
                'error' => 'AI generation failed (HTTP ' . $httpCode . '): ' . substr((string) $resp, 0, 240),
                'prompt' => $prompt,
                'ms' => $elapsedMs,
            ];
        }

        $rawBytes = base64_decode($b64);
        $privateRel = "space-preview/concepts/{$concept->id}_full.jpg";
        Storage::disk('local')->put($privateRel, $rawBytes);

        $previewRel = "space-preview/previews/{$concept->id}_preview.jpg";
        $privateFull = Storage::disk('local')->path($privateRel);
        $previewFull = Storage::disk('public')->path($previewRel);
        $this->resizeExactCover($privateFull, $previewFull, $outW, $outH);

        // Update space primary_image_path to the aspect-aligned before copy so slider matches 100%
        $space->update(['primary_image_path' => $alignedBeforeRel]);

        // Auto-detect exact placed bounding box(es) via Before-vs-After pixel diff!
        $detectedBoxes = $this->detectChangedBoundingBoxes($alignedBeforeFull, $previewFull, $placements->count());
        foreach ($placements->values() as $idx => $pl) {
            if (isset($detectedBoxes[$idx])) {
                $box = $detectedBoxes[$idx];
                $pl->update([
                    'x' => $box['x'],
                    'y' => $box['y'],
                    'w' => $box['w'],
                    'h' => $box['h'],
                    'source' => 'detected',
                ]);
            }
        }

        $quota = $this->getTodayQuota();
        $quota->increment('neurons_used', self::ESTIMATED_NEURONS_PER_EDIT);
        $quota->increment('requests_count', 1);

        return [
            'status' => 'generated',
            'generated_image_path' => $privateRel,
            'preview_image_path' => $previewRel,
            'prompt' => $prompt,
            'neurons' => self::ESTIMATED_NEURONS_PER_EDIT,
            'ms' => $elapsedMs,
        ];
    }
}
