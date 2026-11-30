<?php

namespace Tobuli\Services\Integrations;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/**
 * Estado de las colas de reenvío visto desde la web, sin supervisorctl.
 *
 * - Latido: cada worker, en cada vuelta (aunque esté ocioso), deja su marca en
 *   el hash qmon:workers:{cola}. Un worker con un job largo no late mientras lo
 *   procesa: por eso un job "en ejecución" cuenta como worker vivo.
 * - Contadores: jobs ok por minuto (2 h) y fallidos por hora (25 h).
 * - Tamaños: las listas/zsets que usa el driver redis de Laravel (sin prefijo).
 */
class QueueMonitor
{
    /** Cola => integración (null = despachadores / general). */
    public const QUEUES = [
        'default'                 => null,
        'web-services'            => null,
        'web-services-osinergmin' => 'osinergmin',
        'web-services-sutran'     => 'mtc',
        'web-services-mininter'   => 'mininter',
        'web-services-comsatel'   => 'consatel',
        'web-services-wisetrack'  => 'wisetrack',
        'web-services-sidersales' => 'sidersales',
        'web-services-epscenter'  => 'epscenter',
        'web-services-unigis'     => 'unigis',
        'web-services-securitas'  => 'securitas',
    ];

    const WORKER_TTL = 90;
    const BEAT_EVERY = 15;

    private static array $lastBeat = [];

    public static function listen(): void
    {
        Queue::looping(function (Looping $event) {
            foreach (explode(',', (string) $event->queue) as $queue) {
                self::beat(trim($queue));
            }
        });

        Queue::after(function (JobProcessed $event) {
            if (! array_key_exists($event->job->getQueue(), self::QUEUES)) {
                return;
            }

            self::safe(function () use ($event) {
                $queue = $event->job->getQueue();
                $redis = Redis::connection();
                $key = 'qmon:ok:' . $queue . ':' . now()->format('YmdHi');
                $redis->incr($key);
                $redis->expire($key, 7200);
                $redis->set('qmon:last_ok:' . $queue, time());
                self::beat($queue);
            });
        });

        Queue::failing(function (JobFailed $event) {
            if (! array_key_exists($event->job->getQueue(), self::QUEUES)) {
                return;
            }

            self::safe(function () use ($event) {
                $key = 'qmon:fail:' . $event->job->getQueue() . ':' . now()->format('YmdH');
                $redis = Redis::connection();
                $redis->incr($key);
                $redis->expire($key, 90000);
            });
        });
    }

    private static function beat(string $queue): void
    {
        if ($queue === '' || (self::$lastBeat[$queue] ?? 0) > time() - self::BEAT_EVERY) {
            return;
        }

        self::$lastBeat[$queue] = time();

        self::safe(function () use ($queue) {
            Redis::connection()->hset('qmon:workers:' . $queue, gethostname() . ':' . getmypid(), time());
        });
    }

    /** Foto de todas las colas para el panel. */
    public function snapshot(): array
    {
        $salida = [];

        foreach (self::QUEUES as $queue => $integration) {
            try {
                $salida[] = $this->queue($queue, $integration);
            } catch (\Throwable $e) {
                $salida[] = ['queue' => $queue, 'integration' => $integration, 'status' => 'sin_datos', 'error' => $e->getMessage()];
            }
        }

        return $salida;
    }

    private function queue(string $queue, ?string $integration): array
    {
        $redis = Redis::connection();
        $now = time();

        $waiting = (int) $redis->llen('queues:' . $queue);
        $reserved = (int) $redis->zcard('queues:' . $queue . ':reserved');
        $delayed = (int) $redis->zcard('queues:' . $queue . ':delayed');
        // Reservas vencidas: el job superó retry_after sin terminar
        $stuck = (int) $redis->zcount('queues:' . $queue . ':reserved', '-inf', (string) $now);

        $workers = 0;
        foreach ((array) $redis->hgetall('qmon:workers:' . $queue) as $worker => $ts) {
            if ((int) $ts >= $now - self::WORKER_TTL) {
                $workers++;
            } else {
                $redis->hdel('qmon:workers:' . $queue, $worker);
            }
        }

        $minutos = [];
        for ($i = 0; $i < 60; $i++) {
            $minutos[] = 'qmon:ok:' . $queue . ':' . date('YmdHi', $now - $i * 60);
        }
        $processed = array_sum(array_map('intval', (array) $redis->mget($minutos)));

        $horas = [];
        for ($i = 0; $i < 24; $i++) {
            $horas[] = 'qmon:fail:' . $queue . ':' . date('YmdH', $now - $i * 3600);
        }
        $fallas = array_map('intval', (array) $redis->mget($horas));
        $failed24 = array_sum($fallas);
        $failed1 = $fallas[0] ?? 0;

        $lastOk = $redis->get('qmon:last_ok:' . $queue);

        return [
            'queue'          => $queue,
            'integration'    => $integration,
            'workers'        => $workers,
            'waiting'        => $waiting,
            'reserved'       => $reserved,
            'delayed'        => $delayed,
            'stuck'          => $stuck,
            'processed_1h'   => $processed,
            'failed_24h'     => $failed24,
            'last_ok_at'     => $lastOk ? date('Y-m-d H:i:s', (int) $lastOk) : null,
            'status'         => self::status($workers, $waiting, $reserved, $delayed, $stuck, $failed1),
        ];
    }

    public static function status(int $workers, int $waiting, int $reserved, int $delayed, int $stuck, int $failed1h): string
    {
        if ($stuck > 0) {
            return 'atascada';
        }

        if ($workers === 0 && $reserved === 0 && $waiting > 0) {
            return 'detenida';
        }

        if ($delayed > 0 || $failed1h > 0) {
            return 'reintentando';
        }

        if ($waiting > 0 || $reserved > 0) {
            return 'corriendo';
        }

        return $workers > 0 ? 'inactiva' : 'sin_worker';
    }

    private static function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            // El monitor nunca debe tumbar un worker.
        }
    }
}
