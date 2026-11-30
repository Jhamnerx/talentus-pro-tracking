<?php

use App\Jobs\SendDataOsinergmin;
use App\Services\LogService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * SendDataOsinergmin ante fallos de red sin respuesta HTTP (reset, timeout).
 * Prueba pura: no arranca la aplicacion ni toca la base de datos.
 */
class SendDataOsinergminSinRespuestaTest extends BaseTestCase
{
    private $logService;
    private $mock;
    private $job;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logService = $this->createMock(LogService::class);
        $this->mock = new MockHandler();
        $this->job = new SendDataOsinergminTestable(0, 250, ['token' => 'x', 'logs' => false], ['THK-998']);
        $this->job->preparar($this->logService, microtime(true) + 260);
    }

    private function client(): Client
    {
        return new Client(['handler' => HandlerStack::create($this->mock)]);
    }

    private function tramas(): array
    {
        return [['uuid' => 'u-1', 'plate' => 'THK-998']];
    }

    private function reset(): RequestException
    {
        return new RequestException(
            'cURL error 56: OpenSSL SSL_read: Connection reset by peer, errno 104',
            new Request('POST', SendDataOsinergmin::URL)
        );
    }

    private function timeout(): ConnectException
    {
        return new ConnectException(
            'cURL error 28: Operation timed out',
            new Request('POST', SendDataOsinergmin::URL)
        );
    }

    public function test_connect_exception_no_revienta_el_job_y_se_registra(): void
    {
        $this->mock->append($this->timeout(), $this->timeout());

        $this->logService->expects($this->once())->method('logError')
            ->with('Osinergmin', $this->stringContains('Sin respuesta de PMGO: cURL error 28'), $this->callback(function ($context) {
                return $context['reintento'] === true && $context['placas'] === ['THK-998'];
            }));

        $this->job->enviarTramas($this->client(), $this->tramas());

        $this->assertSame(0, $this->mock->count());
        $this->assertSame([SendDataOsinergmin::RETRY_DELAY], $this->job->pausas);
    }

    public function test_reset_se_reintenta_una_vez_y_si_responde_no_registra_error(): void
    {
        $this->mock->append($this->reset(), new Response(202, [], json_encode(['data' => []])));

        $this->logService->expects($this->never())->method('logError');
        $this->logService->expects($this->once())->method('logStart')
            ->with('Osinergmin', 'Respuesta PMGO procesada', $this->callback(function ($context) {
                return $context['aceptadas'] === 1;
            }));

        $this->job->enviarTramas($this->client(), $this->tramas());

        $this->assertSame(0, $this->mock->count());
        $this->assertSame([SendDataOsinergmin::RETRY_DELAY], $this->job->pausas);
    }

    public function test_sin_tiempo_antes_del_deadline_no_reintenta(): void
    {
        $this->job->preparar($this->logService, microtime(true) + 5);
        $this->mock->append($this->reset());

        $this->logService->expects($this->once())->method('logError')
            ->with('Osinergmin', $this->stringContains('Connection reset by peer'), $this->callback(function ($context) {
                return $context['reintento'] === false;
            }));

        $this->job->enviarTramas($this->client(), $this->tramas());

        $this->assertSame([], $this->job->pausas);
    }
}

class SendDataOsinergminTestable extends SendDataOsinergmin
{
    public $pausas = [];

    public function preparar(LogService $logService, float $deadline): void
    {
        $this->logService = $logService;
        $this->deadline = $deadline;
    }

    protected function pausar(int $segundos): void
    {
        $this->pausas[] = $segundos;
    }
}
