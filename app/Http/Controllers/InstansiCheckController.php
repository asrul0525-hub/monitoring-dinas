<?php

namespace App\Http\Controllers;

use App\Jobs\RunAllChecksJob;
use App\Models\Instansi;
use App\Monitoring\Monitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;

class InstansiCheckController extends Controller
{
    public function checkOne(Instansi $instansi, Monitor $monitor): RedirectResponse
    {
        $lock = Cache::lock("radar:check:{$instansi->id}", 120);

        if (! $lock->get()) {
            return back()->with('status', "Pengecekan {$instansi->nama} sedang berjalan.");
        }

        try {
            $monitor->check($instansi);
        } finally {
            $lock->release();
        }

        return back()->with('status', "Pengecekan {$instansi->nama} selesai.");
    }

    public function checkAll(): RedirectResponse
    {
        if (config('queue.default') === 'sync') {
            RunAllChecksJob::dispatchAfterResponse();

            return back()->with('status', 'Pengecekan seluruh instansi dijadwalkan di latar belakang.');
        }

        RunAllChecksJob::dispatch();

        return back()->with('status', 'Pengecekan seluruh instansi dijadwalkan di latar belakang.');
    }
}
