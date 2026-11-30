<?php

namespace App\Jobs;

use App\Services\Api\SidersalesTokenService;
use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;
use CustomFacades\Repositories\UserRepo;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Job para renovar proactivamente el token OAuth 2.0 (Azure AD — Client Credentials)
 * del servicio Sidersales por cada usuario activo.
 * Programado cada 50 minutos; delega la lógica a SidersalesTokenService.
 */
class RenewSidersalesToken implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public function handle()
    {
        $tokenService = app(SidersalesTokenService::class);
        $users        = UserRepo::getActiveServiceManagers(1, 'sidersales');

        foreach ($users as $user) {
            $service = $user->services['sidersales'] ?? [];

            try {
                $tokenService->refreshToken($user->id, $service);
            } catch (\RuntimeException $e) {
                (new \Tobuli\Services\Integrations\IntegrationReporter('sidersales', $user->id, ! empty($service['logs'])))
                    ->failed(null, null, 'No se pudo renovar el token: ' . $e->getMessage(), 0)
                    ->flush();
            }
        }
    }
}
