<?php
declare(strict_types=1);

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProductOrder
{
    // Same bounds as Actions::pick. SQL permits NULL, ordered after every integer.
    private const MAX = 2147483646;

    private static function ids(mixed $ids): array
    {
        abort_unless(is_array($ids) && array_is_list($ids) && count($ids) >= 2 && count($ids) <= 50000,
            422, '请选择至少两个套餐，并检查排序列表。');
        $seen = [];
        foreach ($ids as $id) {
            abort_unless(is_int($id) && $id > 0 && $id <= 9007199254740991 && !isset($seen[$id]),
                422, '套餐编号无效或重复。');
            $seen[$id] = true;
        }
        return $ids;
    }

    /**
     * Reuse the old weights of the destination slots. Equal weights only work
     * when IDs ascend. Each adjacent ID descent requires one unit of separation.
     * Adding this running count reduces the problem to non-increasing levels.
     */
    private static function weights(array $old, array $order): array
    {
        $original = array_keys($old);
        if ($order === $original) return $old;
        $slots = array_values($old);
        $n = count($order);
        // Only an ascending suffix can retain NULL. Don't treat NULL as zero.
        while ($n && $slots[$n-1] === null && (!isset($order[$n]) || $order[$n-1] < $order[$n])) {
            --$n;
        }
        $weights = array_fill_keys($order, null);
        $drops = $level = [];
        $total = 0;
        for ($i = 0; $i < $n; ++$i) {
            if ($i && $order[$i-1] > $order[$i]) ++$total;
            $drops[$i] = $total;
            $level[$i] = ($slots[$i] ?? 0) + $total;
        }

        // Anchor a longest compatible subsequence of unmoved products, O(n log n).
        // This keeps as many existing fixed-slot weights as the integer gaps allow.
        $floor = -self::MAX + $total;
        $tails = $previous = [];
        for ($i = 0; $i < $n; ++$i) {
            if ($original[$i] !== $order[$i] || $slots[$i] === null ||
                $level[$i] < $floor || $level[$i] > self::MAX) continue;
            $lo = 0;
            $hi = count($tails);
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                if ($level[$tails[$mid]] >= $level[$i]) $lo = $mid + 1;
                else $hi = $mid;
            }
            $previous[$i] = $tails[$lo-1] ?? null;
            $tails[$lo] = $i;
        }
        $anchor = $tails ? end($tails) : null;
        for ($i = $n-1; $i >= 0; --$i) {
            if ($i === $anchor) {
                $floor = $level[$i];
                $anchor = $previous[$i];
            } else {
                $ceiling = $anchor === null ? self::MAX : $level[$anchor];
                $floor = max($floor, min($ceiling, $level[$i]));
            }
            $weights[$order[$i]] = $floor - $drops[$i];
        }
        return $weights;
    }

    public function save(Request $request)
    {
        $user = Portal::account($request);
        abort_unless($user, 401);
        abort_unless(Portal::admin($request, $user) && Accounts::allows($user, 'catalog'), 403);
        abort_unless($request->isJson(), 415);
        // Preserve the JSON array/object distinction, including objects with numeric keys.
        $body = json_decode($request->getContent(), false, 4);
        $original = self::ids($body->original ?? null);
        $ids = self::ids($body->ids ?? null);
        $selected = array_fill_keys($ids, true);
        abort_if(array_diff_key($selected, array_fill_keys($original, true)), 422, '排序中有无效套餐。');

        return DB::transaction(static function () use ($original, $ids, $selected, $user) {
            $rows = DB::table('products')->whereNull('deleted_at')->orderByDesc('sort')->orderBy('id')
                ->lockForUpdate()->get(['id', 'sort']);
            $old = [];
            foreach ($rows as $row) $old[(int)$row->id] = $row->sort === null ? null : (int)$row->sort;
            abort_unless(array_keys($old) === $original, 409, '套餐列表或排序已变化，请刷新后重试。');

            $order = [];
            $next = 0;
            foreach ($original as $id) $order[] = isset($selected[$id]) ? $ids[$next++] : $id;
            $weights = self::weights($old, $order);
            $changes = [];
            foreach ($weights as $id=>$weight) {
                if ($old[$id] !== $weight) $changes[$id] = $weight;
            }
            // Bound parameters only; update existing rows, never insert a missing product.
            foreach (array_chunk($changes, 200, true) as $chunk) {
                $params = [];
                foreach ($chunk as $id=>$weight) {
                    $params[] = $id;
                    $params[] = $weight;
                }
                $cases = str_repeat(' WHEN ? THEN ?', count($chunk));
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $affected = DB::update("UPDATE products SET sort = CASE id$cases END WHERE deleted_at IS NULL AND id IN ($marks)",
                    array_merge($params, array_keys($chunk)));
                abort_unless($affected === count($chunk), 409, '套餐列表已变化，请刷新后重试。');
            }
            if ($changes) {
                DB::table('audit')->insert(['actor'=>$user->name, 'action'=>'product_order', 'created_at'=>now(),
                    'detail'=>'更新排序 '.count($changes).' 条，套餐 #'.implode(',', array_slice(array_keys($changes), 0, 20))]);
            }
            return response()->json(['ok'=>true, 'order'=>$order, 'weights'=>(object)$weights]);
        }, 3);
    }
}
