<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SpacePreviewBomVersion;
use App\Models\SpacePreviewProject;
use App\Models\SpacePreviewSetting;

class SpacePreviewRecommendationService
{
    public const LAUNCH_SET_IDS = [14, 11, 13, 33, 35, 64, 65, 66, 72, 15];

    public function extractDimensionsCm(Product $product): array
    {
        $meta = is_array($product->space_preview_meta) ? $product->space_preview_meta : [];
        if (! empty($meta['width_mm']) && ! empty($meta['height_mm'])) {
            return [
                'w' => (int) round($meta['width_mm'] / 10),
                'h' => (int) round($meta['height_mm'] / 10),
            ];
        }
        if ($product->description && preg_match('/(\d+)\s*[xX×]\s*(\d+)\s*(cm|mm)?/i', $product->description, $m)) {
            $w = (int) $m[1];
            $h = (int) $m[2];
            $unit = strtolower($m[3] ?? 'cm');
            if ($unit === 'mm') {
                $w = (int) round($w / 10);
                $h = (int) round($h / 10);
            }
            return ['w' => max(20, $w), 'h' => max(20, $h)];
        }
        return ['w' => 60, 'h' => 60];
    }

    public function extractDimensions(Product $product): string
    {
        $d = $this->extractDimensionsCm($product);
        return "{$d['w']} x {$d['h']} cm";
    }

    public function liveUnitPriceEgp(Product $product, ?ProductVariant $variant = null): float
    {
        if ($variant && (float) $variant->price_egp > 0) {
            return (float) $variant->price_egp;
        }
        if ((float) $product->price_egp > 0) {
            return (float) $product->price_egp;
        }
        $firstVar = $product->variants()->where('is_active', true)->where('price_egp', '>', 0)->orderBy('price_egp')->first();
        return $firstVar ? (float) $firstVar->price_egp : 0.0;
    }

    public function wallWidthCmFromAnswer(array $answers): int
    {
        $wallSize = $answers['wall_size'] ?? 'medium';
        return match ($wallSize) {
            'small' => 220,
            'large' => 480,
            default => 340,
        };
    }

    public function recommend(string $placeType, string $roomType, array $answers = [], array $preferredProductIds = []): array
    {
        $presets = config('space_preview.presets', []);
        $preset = $presets[$placeType] ?? $presets['custom'];
        $keywords = $preset['preferred_keywords'] ?? [];
        $wallWidthCm = $this->wallWidthCmFromAnswer($answers);

        $products = Product::spacePreviewEligible()
            ->with(['images', 'variants', 'mainCategory'])
            ->get()
            ->filter(fn (Product $p) => $p->images->count() > 0 && $this->liveUnitPriceEgp($p) > 0)
            ->values();

        if ($products->isEmpty()) {
            return [];
        }

        // If customer explicitly picked 1 or 2 products visually, honor their exact choices!
        $preferredIds = array_values(array_unique(array_filter(array_map('intval', $preferredProductIds))));
        if (! empty($preferredIds)) {
            $pickedProducts = [];
            foreach (array_slice($preferredIds, 0, 2) as $pid) {
                $found = $products->firstWhere('id', $pid);
                if ($found) $pickedProducts[] = $found;
            }
            if (! empty($pickedProducts)) {
                return $this->buildPlacements($pickedProducts, $wallWidthCm);
            }
        }

        $budget = $answers['budget'] ?? '';
        $style = mb_strtolower((string) ($answers['style'] ?? '') . ' ' . (string) ($answers['mood'] ?? '') . ' ' . (string) ($answers['family'] ?? ''), 'UTF-8');
        $colors = mb_strtolower((string) ($answers['colors'] ?? ''), 'UTF-8');

        $maxBudget = match ($budget) {
            'under_1000' => 1200,
            '1000_2500' => 2800,
            '2500_5000' => 5500,
            'above_5000' => 25000,
            default => 10000,
        };

        $scored = $products->map(function (Product $p) use ($keywords, $style, $colors, $maxBudget, $placeType, $wallWidthCm) {
            $price = $this->liveUnitPriceEgp($p);
            $dims = $this->extractDimensionsCm($p);
            $haystack = mb_strtolower($p->name . ' ' . ($p->description ?? '') . ' ' . ($p->material ?? ''), 'UTF-8');
            $meta = is_array($p->space_preview_meta) ? $p->space_preview_meta : [];

            $score = 10;

            if (! empty($meta['place_types']) && is_array($meta['place_types']) && in_array($placeType, $meta['place_types'], true)) {
                $score += 25;
            }

            foreach ($keywords as $kw) {
                if (str_contains($haystack, strtolower($kw))) {
                    $score += 8;
                }
            }

            if ((str_contains($style, 'إسلامي') || str_contains($style, 'islamic')) && (str_contains($haystack, 'islamic') || str_contains($haystack, 'kaaba') || str_contains($haystack, 'quls') || str_contains($haystack, 'allah'))) {
                $score += 30;
            }
            if ((str_contains($style, 'نبات') || str_contains($style, 'botanical') || str_contains($style, 'طبيع')) && (str_contains($haystack, 'monstera') || str_contains($haystack, 'botanical') || str_contains($haystack, 'savannah'))) {
                $score += 25;
            }
            if ((str_contains($style, 'مودرن') || str_contains($style, 'modern') || str_contains($style, 'بسيط')) && (str_contains($haystack, 'fluid') || str_contains($haystack, 'geometric') || str_contains($haystack, 'abstract') || str_contains($haystack, 'alpine'))) {
                $score += 20;
            }
            if ((str_contains($colors, 'خشب') || str_contains($colors, 'wood') || str_contains($colors, 'دافئ')) && str_contains($haystack, 'wood')) {
                $score += 6;
            }

            // Wall proportion fit: avoid giant 200cm piece on small 220cm wall
            if ($dims['w'] > $wallWidthCm * 0.72) {
                $score -= 25;
            } elseif ($dims['w'] >= $wallWidthCm * 0.18 && $dims['w'] <= $wallWidthCm * 0.55) {
                $score += 12;
            }

            if ($price <= $maxBudget) {
                $score += 15;
            } else {
                $score -= 20;
            }

            if (in_array($p->id, self::LAUNCH_SET_IDS, true) || $p->id > 76) {
                $score += 10;
            }

            return ['product' => $p, 'score' => $score, 'price' => $price, 'dims' => $dims];
        })->sortByDesc('score')->values();

        $first = $scored->first();
        if (! $first) {
            return [];
        }

        $chosen = [$first['product']];

        // Smart multi-piece rule: on a LARGE wall (>= 450cm), if the first piece is <= 90cm wide and budget allows, suggest a 2nd complementary piece!
        if ($wallWidthCm >= 450 && $first['dims']['w'] <= 90) {
            $remainingBudget = $maxBudget - $first['price'];
            $second = $scored->slice(1)->first(function ($item) use ($remainingBudget, $first) {
                return $item['product']->id !== $first['product']->id
                    && $item['price'] <= max(1200, $remainingBudget)
                    && $item['dims']['w'] <= 110;
            });
            if ($second) {
                $chosen[] = $second['product'];
            }
        }

        return $this->buildPlacements($chosen, $wallWidthCm);
    }

    private function buildPlacements(array $chosenProducts, int $wallWidthCm): array
    {
        $count = count($chosenProducts);
        $result = [];

        foreach ($chosenProducts as $idx => $prod) {
            $dims = $this->extractDimensionsCm($prod);
            $relW = max(0.18, min(0.46, round($dims['w'] / max(180, $wallWidthCm), 2)));
            $relH = max(0.18, min(0.42, round($dims['h'] / 280, 2)));

            if ($count === 1) {
                $x = round(max(0.15, (1.0 - $relW) / 2), 4);
                $y = round(max(0.14, 0.42 - ($relH / 2)), 4);
                $hint = "centered at eye level on the main unobstructed wall (exact real size {$dims['w']}x{$dims['h']} cm, occupying ~" . round($relW * 100) . "% of wall width)";
            } else {
                $x = $idx === 0 ? round(max(0.10, 0.30 - ($relW / 2)), 4) : round(min(0.62, 0.70 - ($relW / 2)), 4);
                $y = round(max(0.15, 0.42 - ($relH / 2)), 4);
                $side = $idx === 0 ? 'left-center' : 'right-center';
                $hint = "mounted on the {$side} section of the main wall with balanced spacing (exact real size {$dims['w']}x{$dims['h']} cm)";
            }

            $result[] = [
                'product' => $prod,
                'hotspot_id' => 'h' . ($idx + 1),
                'x' => $x,
                'y' => $y,
                'w' => $relW,
                'h' => $relH,
                'position_hint' => $hint,
                'unit_price_egp' => $this->liveUnitPriceEgp($prod),
            ];
        }

        return $result;
    }

    public function calculateInstallationPrice(string $option, ?string $governorate, int $pieceCount): ?float
    {
        if ($option !== 'sahl_install' || $pieceCount <= 0) {
            return 0.0;
        }
        $rules = SpacePreviewSetting::getVal('installation_rules', config('space_preview.defaults.installation_rules'));
        $zoneKey = $governorate ?: 'cairo_giza';
        $rule = $rules[$zoneKey] ?? null;
        if (! $rule || $rule['base_egp'] === null || $rule['per_piece_egp'] === null) {
            return null;
        }
        return round((float) $rule['base_egp'] + ((float) $rule['per_piece_egp'] * $pieceCount), 2);
    }

    public function recalculateProjectTotals(SpacePreviewProject $project, string $reason = 'update'): SpacePreviewProject
    {
        $project->load(['spaces.latestConcept.placements.product', 'spaces.latestConcept.placements.variant']);

        $subtotal = 0.0;
        $pieceCount = 0;
        $snapshot = [];

        foreach ($project->spaces as $space) {
            $concept = $space->latestConcept;
            if (! $concept) continue;

            foreach ($concept->placements as $pl) {
                if (! $pl->product) continue;
                $livePrice = $this->liveUnitPriceEgp($pl->product, $pl->variant);
                if ((float) $pl->unit_price_egp !== $livePrice) {
                    $pl->unit_price_egp = $livePrice;
                    $pl->save();
                }

                $isActive = $pl->selected && $pl->status !== 'removed';
                $lineTotal = $isActive ? round($livePrice * max(1, (int) $pl->quantity), 2) : 0.0;
                if ($isActive) {
                    $subtotal += $lineTotal;
                    $pieceCount += max(1, (int) $pl->quantity);
                }

                $snapshot[] = [
                    'placement_id' => $pl->id,
                    'hotspot_id' => $pl->hotspot_id,
                    'product_id' => $pl->product_id,
                    'product_name' => $pl->product->name,
                    'variant_id' => $pl->variant_id,
                    'quantity' => (int) $pl->quantity,
                    'unit_price_egp' => $livePrice,
                    'line_total_egp' => $lineTotal,
                    'status' => $pl->status,
                    'selected' => $isActive,
                ];
            }
        }

        $installPrice = 0.0;
        if ($project->installation_option === 'sahl_install') {
            if ($project->installation_status === 'quoted' || $project->installation_status === 'confirmed') {
                $installPrice = (float) $project->installation_price;
            } else {
                $calc = $this->calculateInstallationPrice('sahl_install', $project->governorate, $pieceCount);
                if ($calc !== null) {
                    $installPrice = $calc;
                    $project->installation_price = $calc;
                } else {
                    $installPrice = 0.0;
                    $project->installation_price = 0.0;
                    $project->installation_status = 'quoted';
                }
            }
        } else {
            $project->installation_price = 0.0;
            $project->installation_status = 'not_selected';
        }

        $shipping = $project->shipping_price !== null ? (float) $project->shipping_price : 0.0;
        $project->subtotal_egp = round($subtotal, 2);
        $project->total_egp = round($subtotal + $installPrice + $shipping, 2);
        $project->save();

        $nextVer = ((int) $project->bomVersions()->max('version_number')) + 1;
        SpacePreviewBomVersion::create([
            'project_id' => $project->id,
            'version_number' => $nextVer,
            'items_snapshot' => $snapshot,
            'subtotal_egp' => $project->subtotal_egp,
            'installation_option' => $project->installation_option,
            'installation_price' => $project->installation_price,
            'shipping_price' => $project->shipping_price,
            'total_egp' => $project->total_egp,
            'reason' => $reason,
            'locked_by_deposit' => (bool) $project->deposit_paid_at,
        ]);

        return $project;
    }
}
