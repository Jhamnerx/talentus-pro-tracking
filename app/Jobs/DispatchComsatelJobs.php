<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Tobuli\Entities\Comsatel;
use Illuminate\Queue\SerializesModels;
use CustomFacades\Repositories\UserRepo;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class DispatchComsatelJobs implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public function handle()
    {
        $users = UserRepo::getActiveServiceManagers(1, 'consatel');

        foreach ($users as $user) {
            $plates = $user->devices()->where('consatel', 1)->get()->pluck('plate_number')->map(function ($plate) {
                return trim($plate);
            })->toArray();

            if (empty($plates)) {
                continue;
            }

            $total = Comsatel::whereIn('placa', $plates)->count();
            if ($total === 0) {
                continue;
            }

            $service = $user->services['consatel'];

            SendDataComsatelJob::dispatch(0, 500, $service, $plates, $user->id);
        }
    }
}
