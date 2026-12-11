<?php

namespace App\Http\Controllers;

use App\Models\SyncRun;
use App\Models\SyncRunIssue;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class StatusController extends Controller
{
    public function index(): View
    {
        $last = SyncRun::query()->latest('id')->first();
        $lastDone = SyncRun::query()->whereIn('status', ['success', 'partial'])->latest('id')->first();

        $issueTotals = collect();
        $issues = collect();

        if ($last !== null) {
            $issueTotals = SyncRunIssue::query()
                ->where('sync_run_id', $last->id)
                ->select('level', 'code', DB::raw('count(*) as n'))
                ->groupBy('level', 'code')
                ->orderByDesc('n')
                ->get();

            $issues = SyncRunIssue::query()
                ->where('sync_run_id', $last->id)
                ->orderByRaw("case level when 'error' then 0 when 'warning' then 1 else 2 end")
                ->orderBy('id')
                ->limit(200)
                ->get();
        }

        return view('status', [
            'last'        => $last,
            'lastDone'    => $lastDone,
            'runs'        => SyncRun::query()->latest('id')->limit(20)->get(),
            'issueTotals' => $issueTotals,
            'issues'      => $issues,
            // Если проходов нет дольше 3 минут, служба, скорее всего, не запущена.
            'silent'      => $last === null || $last->started_at->lt(now()->subMinutes(3)),
            'settings'    => [
                'Файл выгрузки'  => config('wb.stocks_csv'),
                'Склад'          => config('wb.warehouse_id') ?: 'из списка складов WB',
                'Marketplace API' => config('wb.marketplace_url'),
                'Content API'    => config('wb.content_url'),
                'Устаревший файл' => config('wb.stale_after_minutes') . ' мин → ' . (config('wb.stale_action') === 'one' ? 'всем остаток ' . config('wb.stale_amount') : 'не отправлять'),
            ],
        ]);
    }
}
