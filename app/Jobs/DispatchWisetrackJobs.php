<?php

namespace App\Jobs;

use CustomFacades\Repositories\UserRepo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Queue;
use Tobuli\Entities\WiseTrack;

class DispatchWisetrackJobs implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    const QUEUE_NAME = 'web-services-wisetrack';
    const BATCH_SIZE = 500;

    public function handle()
    {
        // Mientras quede trabajo encolado no se despacha más: evita que dos jobs
        // tomen las mismas filas.
        if (Queue::size(self::QUEUE_NAME) > 0) {
            return;
        }

        $users = UserRepo::getActiveServiceManagers(1, 'wisetrack');

        foreach ($users as $user) {
            $plates = $user->devices()->where('wisetrack', 1)->pluck('plate_number')
                ->map(fn ($plate) => trim($plate))
                ->filter()
                ->values()
                ->all();

            if (empty($plates)) {
                continue;
            }

            $service = $user->services['wisetrack'];

            // Rango de ids por job (no offset): resiste los borrados y las filas
            // que se conservan para reintento.
            WiseTrack::whereIn('patente', $plates)
                ->select('id')
                ->chunkById(self::BATCH_SIZE, function ($rows) use ($service, $plates, $user) {
                    SendDataWisetrackJob::dispatch($rows->first()->id, $rows->last()->id, $service, $plates, $user->id);
                });
        }
    }
}
