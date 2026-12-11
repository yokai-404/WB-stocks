<?php

namespace Tests\Feature;

use App\Models\SyncRun;
use App\Models\SyncRunIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatusPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_opens_before_first_run(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Проходов пока не было');
    }

    public function test_page_shows_last_run_and_problems(): void
    {
        $run = SyncRun::create([
            'started_at'    => now(),
            'finished_at'   => now(),
            'status'        => 'partial',
            'rows_total'    => 3038,
            'rows_valid'    => 3034,
            'items_total'   => 2889,
            'items_updated' => 2800,
            'items_failed'  => 89,
            'items_skipped' => 115,
        ]);

        SyncRunIssue::create([
            'sync_run_id' => $run->id,
            'level'       => 'error',
            'code'        => 'duplicate_conflict',
            'line'        => 2544,
            'barcode'     => '2012406876569',
            'message'     => 'Баркод в строках 2544, 2633 с разными остатками',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Обновлено частично')
            ->assertSee('2012406876569')
            ->assertSee('Дубль баркода с разными остатками')
            ->assertSee('2889');
    }

    public function test_failed_run_asks_for_a_human(): void
    {
        SyncRun::create([
            'started_at'    => now(),
            'finished_at'   => now(),
            'status'        => 'failed',
            'error_message' => 'Файл не обновлялся больше 60 мин.: остатки на WB не менялись. Нужен человек',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Проход не удался')
            ->assertSee('Нужен человек');
    }
}
