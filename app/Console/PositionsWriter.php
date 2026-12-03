<?php

namespace App\Console;

use DateTime;
use DateTimeZone;
use App\Events\DeviceEngineChanged;
use App\Events\DevicePositionChanged;
use App\Events\PositionResultRetrieved;
use Bugsnag\BugsnagLaravel\Facades\Bugsnag as Bugsnag;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tobuli\Entities\Device;
use Tobuli\Entities\DeviceSensor;
use Tobuli\Entities\EpsCenter;
use Tobuli\Entities\TraccarPosition as Position;
use Tobuli\Entities\UserDriver;
use Tobuli\Helpers\Alerts\Check\Checker;
use Tobuli\Helpers\LbsLocation\LbsManager;
use Tobuli\Helpers\LbsLocation\Service\LbsInterface;
use Tobuli\Services\EventWriteService;
use Tobuli\Services\Operations\OperationChecker;
use Tobuli\Services\Unigis\UnigisEventMapper;
use Tobuli\Services\Securitas\SecuritasEventMapper;
use Tobuli\Helpers\Teltonika\TeltonikaEvents;

class PositionsWriter
{
    const MIN_DISTANCE = 0.02;
    const PARKED_MIN_DURATION = 120;

    /**
     * @var Device
     */
    protected $device;

    protected $events = [];

    /**
     * @var Position[]
     */
    protected $positions = [];

    protected $position = null;

    protected $prevPosition = null;

    protected $drivers = [];

    protected $alertChecker = null;

    /** @var OperationChecker|null evaluacion de vueltas (modulo de Operaciones), una por lote */
    protected $operationChecker = null;

    protected $debug;

    protected $beaconsPositionWriter;

    protected $max_speed = null;
    protected $min_time_gap = null;
    protected $prev_position_device_object = null;
    protected $apply_network_data = null;
    protected $overwrite_invalid = null;
    protected $resetDriverOnUnknownRfid = null;

    protected $eventWriteService = null;
    protected TaskStatusChanger $taskStatusChanger;
    protected ?LbsInterface $lbsService = null;

    protected ?string $recalculationDate = null;
    protected float $odometerDistance = 0;
    protected array $virtualOdometers = [];

    public function __construct($device, $debug = false)
    {
        $this->device = $device;

        $this->debug = $debug;

        $this->beaconsPositionWriter = new PositionsBeaconsWriter($device, $debug);
        $this->stack = new PositionsStack();

        $this->device->load(['timezone']);

        $this->max_speed = $device->max_speed ?: config('tobuli.max_speed');
        $this->min_time_gap = config('tobuli.min_time_gap');
        $this->prev_position_device_object = config('tobuli.prev_position_device_object');
        $this->apply_network_data = config('tobuli.apply_network_data');
        $this->overwrite_invalid = config('tobuli.overwrite_invalid');
        $this->resetDriverOnUnknownRfid = settings('plugins.reset_driver_on_unknown_rfid.status');

        $this->eventWriteService = new EventWriteService();
        $this->taskStatusChanger = new TaskStatusChanger($device, $debug);
        $this->positionsIpLog = new PositionsIpLogger(config('tobuli.positions_ip_log'));

        $this->forwards = new PositionsForward($this->device, $this->debug);

        if ((bool)config('addon.lbs') && $this->device->lbs) {
            $this->setLbsService();
        }
    }

    protected function line($text = '')
    {
        if (! $this->debug)
            return;

        echo $text . PHP_EOL;
    }

    public function runList($imei)
    {
        $key = 'positions.' . $imei;

        if ($this->debug) {
            $this->line('IMEI: ' . $imei);
            $this->line('Keys: ' . $this->stack->oneCount($key));
            $this->line('Database ID: ' . $this->device->traccar->database_id);
        }

        $p = 0;
        $n = 0;
        $start = microtime(true);

        foreach ($this->stack->getKeyDataList($key) as $data) {
            $s = microtime(true);

            $data = $this->normalizeData($data);

            $n += microtime(true) - $s;

            if (! $data)
                continue;

            $this->proccess($data);
            $this->resetPrevPosition();

            $p += microtime(true) - $s;
        }

        if ($this->debug) {
            $this->line('Keys Process only ' . ($p));
            $this->line('Keys Normalize Time ' . ($n));
            $this->line('Keys Getting Time ' . (microtime(true) - $start - $p));
            $this->line('Keys Process Time ' . (microtime(true) - $start));
        }

        $this->write();
    }

    protected function normalizeData($data)
    {
        if (! empty($data['deviceId']))
            $data['imei'] = $data['deviceId'];

        if (! empty($data['uniqueId']))
            $data['imei'] = $data['uniqueId'];

        if (empty($data['imei']))
            return false;

        $data = array_merge([
            'altitude'  => 0,
            'course'    => null,
            'latitude'  => null,
            'longitude' => null,
            'speed'     => 0,
            'distance'  => 0,
            'valid'     => 1,
            'protocol'  => null,

            'ack'         => empty($data['fixTime']),
            'attributes'  => [],
            'server_time' => date('Y-m-d H:i:s'),
        ], $data);

        $data['speed'] = floatval($data['speed']) * 1.852;
        $data['altitude'] = floatval($data['altitude']);

        if ($data['ack']) {
            if (! empty($data['deviceTime'])) {
                $data['device_time'] = date('Y-m-d H:i:s', $data['deviceTime'] / 1000);
            } else {
                $data['device_time'] = null;
            }
        } else {
            $data['device_time'] = date('Y-m-d H:i:s', $data['fixTime'] / 1000);
        }

        if (is_null($data['device_time'])) {
            $data['device_time'] = $this->device->getDeviceTime() ?? date('Y-m-d H:i:s');
        }

        if (in_array($data['protocol'], ['gt06', 'gt062', 'h02'])) {
            $current = strtotime($data['device_time']);

            //2007-01-01
            if ($current < 1167609600)
                $data['device_time'] = date('Y-m-d H:i:s', $current + 619315200);
        }

        $data['time'] = $data['device_time'];

        if ($this->device->timezone) {
            $data['time'] = date('Y-m-d H:i:s', strtotime($this->device->timezone->zone, strtotime($data['time'])));
        }

        if ($data['time'] == $this->device->getTime() && time() - strtotime($this->device->getServerTime()) > 60)
            $data['ack'] = true;

        if ($this->isSkipableOsmand($data)) {
            $this->line('Osmand skipable');
            return false;
        }

        //Outdated check for 90 days
        if (time() - strtotime($data['time']) > 7776000) {
            $this->line('Bad date - outdated: ' . $data['time']);
            return false;
        }

        //Future check for 1 day
        if (strtotime($data['time']) - time() > 86400) {
            $this->line('Bad date - future: ' . $data['time']);
            return false;
        }

        if ($overwrite = $this->getProtocolConfig($data['protocol'], 'overwrite'))
            $data['protocol'] = $overwrite;

        if ($this->getProtocolConfig($data['protocol'], 'bypass_invalid'))
            $data['valid'] = 1;

        $this->checkLbs($data);

        $parameters = [];
        foreach ((is_array($data['attributes']) ? $data['attributes'] : []) as $key => $value) {
            $key = preg_replace('/[^a-zA-Z0-9_-]/s', '', $key);
            $key = strtolower($key);
            $parameters[$key] = is_string($value)
                ? str_replace('&', '', $value)
                : $value;
        }
        $parameters['valid'] = $data['valid'];
        $parameters[Position::VIRTUAL_ENGINE_HOURS_KEY] = 0;

        if ($this->apply_network_data && $networkData = Arr::get($data, 'network.cellTowers.0')) {
            $parameters = array_merge($parameters, $this->networkParameters($networkData));
        }

        $gsmSignal = Arr::get($data, 'network.cellTowers.0.signalStrength');
        if (!is_null($gsmSignal))
            $parameters['gsmsignal'] = $gsmSignal;

        $accuracy = Arr::get($data, 'accuracy');
        if (!is_null($accuracy))
            $parameters['accuracy'] = $accuracy;

        if ($this->getProtocolConfig($data['protocol'], 'mergeable') && $prevPosition = $this->getPrevPosition($data['time'])) {
            $excepts = $this->getProtocolConfig($data['protocol'], 'expects') ?? [];
            $excepts = array_merge(['alarm', 'result', 'sat'], $excepts);

            $prevParameters = Arr::except($prevPosition->parameters, $excepts);
            $parameters = array_merge($prevParameters, $parameters);
        }

        if (! empty($parameters['ip'])) {
            $this->positionsIpLog->add($data['imei'], $parameters['ip']);
            unset($parameters['ip']);
        }

        $data['parameters'] = $parameters;

        $params = empty($this->device->parameters) ? [] : json_decode($this->device->parameters, true);
        $params = empty($params) ? [] : array_flip($params);
        $params = array_map(function ($val) {
            return strtolower($val);
        }, $params);

        $merge = array_keys(array_merge($parameters, $params));
        if (count($params) != count($merge)) {
            $this->device->parameters = json_encode($merge);
        }

        return $data;
    }

    protected function checkLbs(array &$data): void
    {
        if (!$this->lbsService) {
            return;
        }

        if (empty($data['network'])) {
            return;
        }

        try {
            $response = $this->lbsService->getLocation($data['network']);
        } catch (\Exception $e) {
            $this->line('LBS get location: ' . $e->getMessage());

            return;
        }

        $data['latitude'] = $response['lat'];
        $data['longitude'] = $response['lng'];
        $data['accuracy'] = $response['accuracy'];
        $data['valid'] = 1;
    }

    /**
     * Normaliza la celda GSM de `network.cellTowers.0` a parametros en
     * minusculas, siguiendo la misma convencion que el resto de atributos.
     *
     * Protocolos como gt06 mandan mcc y mnc por separado y nunca el numero de
     * operador plano; Teltonika (I/O 241) manda el concatenado. Aqui se rearma
     * para que ambos casos alimenten el mismo parametro `operator`.
     */
    protected function networkParameters(array $cellTower): array
    {
        $map = [
            'mobileCountryCode' => 'mcc',
            'mobileNetworkCode' => 'mnc',
            'locationAreaCode'  => 'lac',
            'cellId'            => 'cellid',
            'radioType'         => 'radiotype',
        ];

        $parameters = [];

        foreach ($map as $from => $to) {
            $value = Arr::get($cellTower, $from);

            if (is_null($value) || $value === '')
                continue;

            $parameters[$to] = $value;
        }

        // mcc * 100 + mnc solo es reversible con mnc de 2 digitos.
        if (isset($parameters['mcc'], $parameters['mnc']) && $parameters['mnc'] < 100)
            $parameters['operator'] = $parameters['mcc'] * 100 + $parameters['mnc'];

        return $parameters;
    }

    protected function isHistory($time = null)
    {
        if (is_null($time) && $this->position)
            $time = $this->position->time;

        return strtotime($time) < strtotime($this->device->getTime());
    }

    protected function isChanged($current, $previous)
    {
        if (empty($previous))
            return true;

        if (round($current->speed, 1) != round($previous->speed, 1))
            return true;

        if ($current->distance > self::MIN_DISTANCE)
            return true;

        if ((strtotime($current->time) - strtotime($previous->time)) >= $this->min_time_gap)
            return true;

        $escape = [
            'distance',
            'totaldistance',
            'sequence',
            'power',
            'index',
            'axisx',
            'axisy',
            'axisz',
            Position::VIRTUAL_ENGINE_HOURS_KEY
        ];

        $currentParameters  = Arr::except($current->parameters, $escape);
        $previousParameters = Arr::except($previous->parameters, $escape);

        if ($currentParameters != $previousParameters)
            return true;

        return false;
    }

    protected function getPrevPosition($time = null)
    {
        if (! is_null($this->prevPosition))
            return $this->prevPosition;

        if (is_null($time) && $this->position)
            $time = $this->position->time;

        if (empty($time))
            return $this->getLastPosition();

        $_time = strtotime($time);

        if ($this->positions) {
            foreach ($this->positions as $position) {
                $positionTime = strtotime($position->time);

                if ($positionTime > $_time)
                    break;

                $this->prevPosition = $position;

                if ($positionTime < $_time)
                    continue;

                break;
            }
        }

        if ($this->prevPosition && $this->isHistory($time)) {
            $prevTime = strtotime($this->prevPosition->time);
            $timeDiff = $_time - $prevTime;

            if ($timeDiff > 300 || $timeDiff < 0) {
                $this->line('Getting history prev with time ' . $time);

                $storedPosition = $this->getPrevHistoryPosition($time);

                if ($storedPosition && strtotime($storedPosition->time) > $prevTime)
                    $this->prevPosition = $storedPosition;
            }
        }

        if ($this->prev_position_device_object && is_null($this->prevPosition) && ! $this->isHistory($time))
            $this->prevPosition = $this->getLastPosition();

        if (is_null($this->prevPosition)) {
            $this->line('Getting history prev with null');

            $this->prevPosition = $this->getPrevHistoryPosition($time);
        }

        return $this->prevPosition;
    }

    protected function getPrevValidPosition($time = null)
    {
        if (is_null($time) && $this->position)
            $time = $this->position->time;

        $prevPosition = $this->getPrevPosition($time);

        if ($prevPosition && $prevPosition->isValid())
            return $prevPosition;

        if (!$this->isHistory() && $current = $this->getLastPosition()) {

            if (filter_var($current->getParameter('valid'), FILTER_VALIDATE_BOOLEAN))
                return $current;

            $distance = getDistance(
                $this->position->latitude,
                $this->position->longitude,
                $current->latitude,
                $current->longitude
            );

            if ($distance < 0.1)
                return $current;
        }

        if (empty($this->device->traccar->lastValidLatitude) && empty($this->device->traccar->lastValidLongitude))
            return null;

        $this->line('Getting previous valid');

        return $this->getPrevHistoryPosition($time, true);
    }

    protected function getPrevHistoryPosition($time, $onlyValid = false)
    {
        try {
            return $this->device->positions()
                ->orderliness()
                ->where('time', '<=', $time)
                ->when($onlyValid, function ($query) {
                    $query->where('valid', '>', 0);
                })
                ->first();
        } catch (\Exception $e) {
            return null;
        }
    }

    protected function getLastPosition()
    {
        if (! $this->device->traccar)
            return null;

        if (empty($this->device->traccar->lastValidLatitude) && empty($this->device->traccar->lastValidLongitude))
            return null;

        $position = new Position([
            'server_time' => $this->device->traccar->server_time,
            'device_time' => $this->device->traccar->device_time,
            'time'        => $this->device->traccar->time,
            'latitude'    => $this->device->traccar->lastValidLatitude,
            'longitude'   => $this->device->traccar->lastValidLongitude,
            'speed'       => $this->device->traccar->speed,
            'course'      => $this->device->traccar->course,
            'altitude'    => $this->device->traccar->altitude,
            'protocol'    => $this->device->traccar->protocol,
            'other'       => $this->device->traccar->other,
        ]);

        $position->id    = $this->device->traccar->latestPosition_id;
        $position->valid = 1;
        //$position->valid = filter_var($position->getParameter('valid'), FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

        return $position;
    }

    protected function proccess($data)
    {
        $this->debugDoutTrace($data);

        if ($result = $data['parameters']['result'] ?? null) {
            event(new PositionResultRetrieved($this->device, is_scalar($result) ? $result : json_encode($result)));
        }

        if (! $this->device->traccar)
            return;

        $this->position = new Position($data);
        $this->position->ack = $data['ack'];

        $prevPosition = $this->getPrevPosition();
        $this->position->setParameter('totaldistance', $prevPosition ? $prevPosition->getParameter('totaldistance', 0) : 0);
        $this->position->setParameter('valid', $this->position->isValid() ? 'true' : 'false');
        $this->position->setParameter(Position::VIRTUAL_ENGINE_HOURS_KEY, $this->getVirtualEngineHours());

        if ($this->position->ack && $this->isHistory($this->position->time))
            return;

        $lastValidPosition = $this->getPrevValidPosition();

        if (!$this->isValidPositionLatLng($this->position)) {
            if ($lastValidPosition) {
                $this->position->latitude = $lastValidPosition->latitude;
                $this->position->longitude = $lastValidPosition->longitude;
            } else {
                $this->position->valid = 0;
            }
        }

        if ($this->position->speed > $this->max_speed)
            $this->position->speed = $lastValidPosition ? $lastValidPosition->speed : $this->max_speed;

        //if (is_null($this->position->course) && $lastValidPosition)
        //    $this->position->course = $lastValidPosition->course;

        if (empty($this->position->course) && $lastValidPosition)
            $this->position->course = getCourse(
                $this->position->latitude,
                $this->position->longitude,
                $lastValidPosition->latitude,
                $lastValidPosition->longitude
            );


        if ($this->position->valid && $lastValidPosition) {
            $this->position->distance = getDistance(
                $this->position->latitude,
                $this->position->longitude,
                $lastValidPosition->latitude,
                $lastValidPosition->longitude
            );

            $skipProtocols = ['upro'];

            if (
                $this->device->valid_by_avg_speed &&
                ! in_array($this->position->protocol, $skipProtocols) &&
                $this->position->distance > 10 &&
                $this->getLastPosition() && $this->getLastPosition()->id > 50
            ) {
                $time = strtotime($this->position->time) - strtotime($lastValidPosition->time);

                if ($time > 0) {
                    $avg_speed = $this->position->distance / ($time / 3600);

                    if ($avg_speed > $this->max_speed) {
                        $this->position->valid = 0;
                    }
                } else {
                    $this->position->valid = 0;
                }
            }
        }

        // Detectar solución GNSS corrupta (saltos imposibles de altitud/velocidad/posición)
        $this->detectGnssGlitch($lastValidPosition);

        //tmp
        if (! $this->position->isValid()) {
            $this->position->distance = 0;

            if ($this->overwrite_invalid && $lastValidPosition) {
                $this->position->latitude = $lastValidPosition->latitude;
                $this->position->longitude = $lastValidPosition->longitude;
            }
        }
        $sat = $this->position->getParameter('sat');

        if ($sat !== null && $sat < 4) {

            if ($lastValidPosition) {

                $this->position->latitude = $lastValidPosition->latitude;
                $this->position->longitude = $lastValidPosition->longitude;
                $this->position->speed = 0;
            } else {

                $this->position->valid = 0;
            }
        }
        if ($lastValidPosition) {

            if ($this->position->distance > 1) { // mas de 1 km

                $time = strtotime($this->position->time) - strtotime($lastValidPosition->time);

                if ($time < 30) {

                    $this->position->valid = 0;
                    return;
                }
            }
        }
        $distance = round($this->position->distance * 1000, 2);

        $this->position->setParameter('distance', $distance);

        // Detectar y corregir velocidad fantasma (ghost speed)
        $this->correctGhostSpeed($distance);

        // Detectar salto de posición desde parada (jump from stop)
        $this->detectJumpFromStop($distance, $lastValidPosition);

        // Registrar (modo sombra, solo log) el evento nativo de exceso de velocidad
        // en geocerca que reporta el propio equipo Teltonika (AVL 157 en FTC927,
        // AVL por zona en familia FMB/FMC/FMU/FMM incl. FMC920)
        $this->detectNativeGeofenceSpeedEvent();

        $totalDistance = $lastValidPosition ? $lastValidPosition->getParameter('totaldistance', 0) : 0;

        if ($this->position->isValid()) {
            $totalDistance += $distance;
            $this->odometerDistance += $this->position->distance;
        }

        $this->position->setParameter('totaldistance', $totalDistance);
        $this->position->setParameter('valid', $this->position->isValid() ? 'true' : 'false');
        $this->position->setParameter(Position::VIRTUAL_ENGINE_HOURS_KEY, $this->getVirtualEngineHours());

        $this->setSensors();

        if ($this->checkableAlerts()) {
            $this->alerts();
        }

        $this->operations();

        if ($this->events || $this->isChanged($this->position, $this->getPrevPosition())) {
            $this->addPosition($this->position);

            if ($this->isHistory()) {
                $this->setHistoryRecalculation($this->position);
            }
        }

        // MUST ALWAYS BE CALLED AFTER OTHER PARAMETERS ARE SET!!
        $this->setTraccarDeviceMovedAt($this->position);
        $this->setTraccarDeviceStopedAt($this->position);
        $this->setTraccarDeviceMoveBeginAt($this->position);
        $this->setTraccarDeviceStopBeginAt($this->position);
        $this->setTraccarDeviceParkEndAt($this->position);
        $this->setTraccarDeviceEngineAt($this->position);

        if (!$this->isHistory()) {
            if ($this->position->isValid()) {
                $this->setTraccarDevicePosition($this->position);
            }

            $this->setTraccarDeviceData($this->position);
            $this->taskStatusChanger->process($this->position);
        }

        $this->setCurrentDriver($this->position);

        $this->forwards->process($this->position);

        if ($this->events || count($this->positions) > 100) {
            $this->write();
        }


        if ($this->device->mtc) {

            //REGISTRAR BASE DE DATOS MTC SUTRAN
            $this->saveDataSutran($this->device, $this->position);
        }

        if ($this->device->osinergmin) {

            //REGISTRAR BASE DE DATOS OSINERGMIN
            $this->saveDataOsinergmin($this->device, $this->position);
        }

        if ($this->device->mininter) {

            //REGISTRAR BASE DE DATOS MININTER
            $this->saveDataMininter($this->device, $this->position);
        }

        if ($this->device->consatel) {
            //REGISTRAR BASE DE DATOS COMSATEL

            $this->position->protocol == 'teltonika' ? $this->saveDataComsatel($this->device, $this->position) : \Log::info('No se pudo registrar en la base de datos Comsatel la placa: ' . $this->device->plate_number);
        }

        if ($this->device->wisetrack) {
            $this->saveDataWisetrack($this->device, $this->position);
        }

        if ($this->device->sidersales) {
            //REGISTRAR BASE DE DATOS SIDERSALES (Gerdau)
            $this->saveDataSidersales($this->device, $this->position);
        }

        if ($this->device->epscenter) {
            //REGISTRAR BASE DE DATOS EPS CENTER
            $this->saveDataEpsCenter($this->device, $this->position);
        }

        if ($this->device->unigis) {
            //REGISTRAR COLA UNIGIS (Pacasmayo / Geojavar)
            $this->saveDataUnigis($this->device, $this->position);
        }

        if ($this->device->securitas) {
            //REGISTRAR COLA SECURITAS GLOBALAVL
            $this->saveDataSecuritas($this->device, $this->position);
        }
    }

    /**
     * Encola la posicion para UNIGIS. Fechas en UTC tal como las guarda Traccar:
     * fecha_hora_evento = device_time (hora del GPS), fecha_hora_recepcion =
     * server_time (hora en que recibimos la trama). La placa se normaliza al
     * enviar, pero se guarda ya normalizada para poder filtrar por ella.
     */
    public function saveDataUnigis($device, $position)
    {
        try {
            $deviceTime = new DateTime($position->device_time ?: 'now', new DateTimeZone('UTC'));
            $serverTime = new DateTime($position->server_time ?: 'now', new DateTimeZone('UTC'));

            $device->dataUnigis()->create([
                'device_id'            => $device->id,
                'dominio'              => UnigisEventMapper::normalizePlate($device->plate_number),
                'codigo'               => UnigisEventMapper::codeFor($position),
                'latitud'              => $position->latitude,
                'longitud'             => $position->longitude,
                'altitud'              => (int) round((float) $position->altitude),
                'velocidad'            => (int) round((float) $position->speed),
                'rumbo'                => ((int) round((float) $position->course)) % 360,
                'fecha_hora_evento'    => $deviceTime->format('Y-m-d H:i:s'),
                'fecha_hora_recepcion' => $serverTime->format('Y-m-d H:i:s'),
                'crudo'                => json_encode([
                    'event'    => $position->getParameter('event'),
                    'ignition' => $position->getParameter('ignition'),
                    'motion'   => $position->getParameter('motion'),
                    'io250'    => $position->getParameter('io250'),
                    'io253'    => $position->getParameter('io253'),
                ]),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Encola la posicion para Securitas GlobalAVL con el evento ya armado
     * (SecuritasEventMapper). event_time = device_time en UTC.
     */
    public function saveDataSecuritas($device, $position)
    {
        try {
            $event = SecuritasEventMapper::build($device, $position);
            $eventTime = new DateTime($position->device_time ?: 'now', new DateTimeZone('UTC'));

            $device->dataSecuritas()->create([
                'device_id'  => $device->id,
                'event_type' => $event['type'],
                'event_time' => $eventTime->format('Y-m-d H:i:s'),
                'payload'    => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function saveDataEpsCenter($device, $position)
    {
        $timezone   = new DateTimeZone('America/Lima');
        $deviceTime = new DateTime($position->device_time);
        $deviceTime->setTimezone($timezone);

        // Mapear nivel de batería (porcentaje 1-100) a escala 1-5
        // El parámetro 'batterylevel' es enviado por el equipo GPS (sensor tipo Batería)
        $batteryPct = (int) $position->getParameter('batterylevel', 100);
        $bateria    = (int) ceil($batteryPct / 20);
        $bateria    = max(1, min(5, $bateria ?: 5));

        // Extraer el id_transporte del nombre del dispositivo (número después del '|')
        // Ejemplo: "EPS CHACHAPOYAS | 1" → id_transporte = "1"
        $idTransporte = null;
        if (str_contains($device->name, '|')) {
            $idTransporte = trim(explode('|', $device->name, 2)[1]);
        }

        if (empty($idTransporte)) {
            return; // Sin id_transporte válido, no registrar
        }

        $device->dataEpsCenter()->create([
            'device_id'     => $device->id,
            'id_empresa'    => $device->object_owner,
            'id_transporte' => $idTransporte,
            'telefono'      => '999999999',
            'latitud'       => round($position->latitude, 8),
            'longitud'      => round($position->longitude, 8),
            'fecha'         => $deviceTime->format('Y-m-d'),
            'hora'          => $deviceTime->format('H:i:s'),
            'velocidad'     => round($position->speed, 2),
            'bateria'       => $bateria,
            'mensaje'       => 'Ok',
        ]);
    }

    public function saveDataSidersales($device, $position)
    {
        $timezone = new DateTimeZone('America/Lima');
        $deviceTime = new DateTime($position->device_time);
        $deviceTime->setTimezone($timezone);

        $device->dataSidersales()->create([
            'device_id'       => $device->id,
            'placa'           => trim($device->plate_number),
            'latitud'         => $position->latitude,
            'longitud'        => $position->longitude,
            'velocidadKPH'    => round($position->speed, 2),
            'fechaHoraGPS'    => $deviceTime->format('Y-m-d H:i:s'),
            'rucTransportista' => $device->registration_number,
            'ProveedorGPS'    => 'TALENTUS TECHNOLOGY SAC',
        ]);
    }

    public function saveDataWisetrack($device, $position)
    {
        $transportista = $device->object_owner; // 
        // Convertir la fecha y hora al formato requerido (UTC)
        $fechaHora = date('Y-m-d H:i:s', strtotime($position->device_time));

        // Determinar el número de evento basado en la lógica del dispositivo
        $numeroEvento = $this->getEventNumber($position);
        $device->dataWisetrack()->create([
            'device_id' => $device->id,
            'patente' => trim($device->plate_number),
            'fecha_hora' => $fechaHora,
            'latitud' => number_format($position->latitude, 6, ',', ''), // Requiere coma en vez de punto
            'longitud' => number_format($position->longitude, 6, ',', ''), // Requiere coma en vez de punto
            'direccion' => $position->course,
            'velocidad' => intval($position->speed),
            'estado_registro' => $position->valid ? 1 : 0,
            'estado_ignicion' => $position->getParameter('ignition') == "true" ? 1 : 0,
            'numero_evento' => $numeroEvento,
            'odometro' => round($position->getParameter('totaldistance') / 1000, 2),
            'imei' => $device->imei,
            'transportista' => $transportista,
        ]);
    }

    /**
     * Método para obtener el número de evento basado en los parámetros del dispositivo.
     */
    private function getEventNumber($position)
    {

        if ($position->getParameter('event') == "239" && $position->getParameter('ignition') == "true") {
            return 29; // Ignición encendida
        } elseif ($position->getParameter('event') == "239" && $position->getParameter('ignition') == "false") {
            return 28; // Ignición apagada
        } elseif ($position->getParameter('event') == "9") {
            return 42; // Botón de pánico
        } elseif ($position->valid && $position->getParameter('ignition') == "true") {
            return 45; // Posición online con ignición encendida
        } elseif ($position->valid && $position->getParameter('ignition') == "false") {
            return 46; // Posición online con ignición apagada
        } else {
            return 47; // Posición offline
        }
    }


    public function saveDataComsatel($device, $position)
    {
        $evento = 1;
        $params = $position->parameters;

        // Los parámetros vuelven del XML como texto: ignition llega "true" /
        // "false", y en PHP "false" == true. Por eso se compara el texto.
        // El decoder del fork no deja io246/io249/io252/io253: los pasa a
        // alarm (tow, jamming, powerCut, hardAcceleration…) y solo cuando el
        // valor es > 0. TeltonikaEvents lo resuelve, con io{ID} de respaldo.
        switch ((int) $position->getParameter('event')) {
            case 239:
                $ignition = strtolower(trim((string) $position->getParameter('ignition')));
                $evento = in_array($ignition, ['1', 'true'], true) ? 3 : 2;
                break;

            case 252:
                $evento = TeltonikaEvents::isActive(252, $params) ? 7 : 6; // 7 desconectada, 6 reconectada
                break;

            case 246:
                if (TeltonikaEvents::isActive(246, $params)) {
                    $evento = 11;
                }
                break;

            case 249:
                $evento = TeltonikaEvents::isActive(249, $params) ? 12 : 13;
                break;

            case 253:
                $type = TeltonikaEvents::greenDrivingType($params);
                if ($type === 1) {
                    $evento = 16;
                } elseif ($type === 2) {
                    $evento = 17;
                }
                break;
        }


        $others = $this->parseString($position->other);
        $device->dataComsatel()->create(
            [
                //'id' => Str::uuid()->toString(),
                'device_id' => $device->id,
                'placa' => trim($this->device->plate_number),
                'velocidad' => round($position->speed),
                'satelites' => $position->getParameter('sat'),
                'rumbo' => $position->course,
                'altitud' => $position->altitude,
                'latitud' => $position->latitude,
                'longitud' => $position->longitude,
                'timestamp' => strtotime($position->device_time),
                'gpsDateTime'  => gmdate('YmdHis', strtotime($position->device_time)),
                'evento' => $evento,
                'ignition' => $position->getParameter('ignition'),
                'odometro' => $position->getParameter('totaldistance'),
                'horometro' => $position->getParameter('enginehours'),
                'batery_level' => intval($position->getParameter('io113') ? $position->getParameter('io113') : 0),
                'valid' => $position->valid,
                'fuente' => 'TALENTUS TECHNOLOGY EIRL',
                'other' => $others,
            ]
        );
    }

    public function saveDataMininter($device, $position)
    {
        $idMunicipalidad = "";
        $ubigeo = "";


        $user = $device->users->where('is_municipalidad', true)->first();

        if ($user && $user->is_municipalidad) {

            $idMunicipalidad =  $user->token_muni;
            $ubigeo = $user->ubigeo_muni;
        }

        $others = $this->parseString($position->other) ?: [];

        // Las tramas de respuesta a comando (type=6, result=...) no traen
        // ignition/motion: se toma el último valor conocido o "false", porque
        // la columna es NOT NULL y la excepción cortaba el lote de insert:run.
        $prev = ($this->prevPosition && $this->prevPosition !== $position) ? $this->prevPosition : null;
        $ignition = $others['ignition'] ?? ($prev ? $prev->getParameter('ignition') : null) ?? 'false';
        $motion = $others['motion'] ?? ($prev ? $prev->getParameter('motion') : null) ?? 'false';

        $device->dataMininter()->create(
            [
                'device_id' => $device->id,
                'alarma' => 0,
                'altitud' => $position->altitude,
                'angulo' => $position->course,
                'distancia' => $others['distance'] ?? 0,
                'fechaHora' => $position->time,
                'timestamp' => strtotime($position->device_time),
                'horasMotor' => $position->getParameter(Position::VIRTUAL_ENGINE_HOURS_KEY),
                'idMunicipalidad' => $idMunicipalidad,
                'ignition' => $ignition,
                'imei' => $device->imei,
                'latitud' => $position->latitude,
                'longitud' => $position->longitude,
                'motion' => $motion,
                'placa' => $device->plate_number,
                'totalDistancia' => $others['totaldistance'] ?? 0,
                'totalHorasMotor' => $others['enginehours'] ?? 0,
                'ubigeo' => $ubigeo,
                'valid' => $position->valid,
                'velocidad' => $position->speed,
                'other' => $others,
            ]
        );
    }

    public function saveDataOsinergmin($device, $position)
    {
        $others = $this->parseString($position->other);
        $device->osinergminData()->create(
            [
                'plate' => $device->plate_number,
                'latitud' => $position->latitude,
                'longitud' => $position->longitude,
                'altitude' => $position->altitude,
                'direction' => $position->course,
                'speed' => $position->speed,
                'timestamp' => strtotime($position->device_time),
                'time_device' => $position->device_time,
                'other' => $others,
            ]
        );
    }

    public function saveDataSutran($device, $position)
    {
        // Verificar primero si aplica validaciones técnicas (CTR + velocidad > 95)
        if ($device->object_owner && strpos($device->object_owner, 'CTR') !== false && $position->speed > 95) {
            // Ejecutar validaciones técnicas
            $this->saveValidacionesTecnicas($device, $position);
            // No guardar en tabla Sutran y salir de la función
            return;
        }

        // Obtener la última posición registrada
        $prevPosition = $this->getPrevPosition($position->time);

        // Definir los umbrales de cambio permitidos
        $speedThreshold = 30; // km/h
        $timeThreshold = 5; // seconds

        // Convertir device_time a zona horaria "America/Lima"
        $timezone = new DateTimeZone('America/Lima');
        $deviceTime = new DateTime($position->device_time);
        $deviceTime->setTimezone($timezone);

        // Verificar que la fecha no sea mayor a 15 días
        $now = new DateTime('now', $timezone);
        $interval = $now->diff($deviceTime);
        if ($interval->days > 15) {
            return; // No registrar la nueva posición
        }

        if ($prevPosition) {
            $prevDeviceTime = new DateTime($prevPosition->device_time);
            $prevDeviceTime->setTimezone($timezone);

            $speedDifference = abs($position->speed - $prevPosition->speed);
            $timeDifference = $deviceTime->getTimestamp() - $prevDeviceTime->getTimestamp();

            // Validar si la velocidad anterior es 0 y la nueva velocidad es alta
            if (($prevPosition->speed <= 10) && $position->speed >= 50) {
                $this->position->valid = 0; // Invalidar la posición
                return; // No registrar la nueva posición
            }

            if ($timeDifference <= $timeThreshold && $speedDifference > $speedThreshold) {
                $this->position->valid = 0; // Invalidar la posición
                return; // No registrar la nueva posición
            }
        }

        if ($position->valid) {
            $others = $this->parseString($position->other);
            $device->sutran()->create(
                [
                    'plate' => trim($this->device->plate_number),
                    'latitud' => $position->latitude,
                    'longitud' => $position->longitude,
                    'direction' => $position->course,
                    'speed' => $position->speed,
                    'time_device' => $position->device_time,
                    'other' => $others,
                ]
            );
        } else {
            // Convierte la fecha y hora de UTC a un timestamp
            $timestamp = strtotime($position->device_time);

            // Establece la zona horaria a Lima/Perú
            $timezone = new DateTimeZone('America/Lima');

            // Crea un objeto DateTime y establece la hora desde el timestamp
            $date = new DateTime();
            $date->setTimestamp($timestamp);
            $date->setTimezone($timezone);
            // Formatea la fecha y hora en la zona horaria de Lima/Perú
            $gps_date = $date->format('Y-m-d H:i:s');
            // Log::error("POSICION INVALIDA: " . $this->device->plate_number . '|' . $device->id . '|' . $position->latitude . '|' . $position->longitude . '|' . $position->speed . '|' . $position->course . '|' . $gps_date);
        }
    }

    public function parseString($xmlString)
    {

        // Cargar la cadena XML
        $xml = simplexml_load_string($xmlString);

        // Convertir a array asociativo
        $array = json_decode(json_encode($xml), true);

        // Imprimir el array
        return $array;
    }

    /**
     * Filtra posiciones con velocidad mayor a 95 km/h para dispositivos CTR
     * y guarda registro en canal "validaciones tecnicas"
     */
    public function saveValidacionesTecnicas($device, $position)
    {
        // Verificar si el dispositivo tiene "CTR" en object_owner
        if (!$device->object_owner || strpos($device->object_owner, 'CTR') === false) {
            return;
        }

        // Filtrar solo posiciones con velocidad mayor a 95 km/h
        if ($position->speed <= 95) {
            return;
        }

        // Convertir device_time a zona horaria "America/Lima"
        $timezone = new DateTimeZone('America/Lima');
        $deviceTime = new DateTime($position->device_time);
        $deviceTime->setTimezone($timezone);

        // Preparar datos para validaciones técnicas
        $validacionData = [
            'device_id' => $device->id,
            'plate' => trim($device->plate_number),
            'object_owner' => $device->object_owner,
            'latitud' => $position->latitude,
            'longitud' => $position->longitude,
            'velocidad' => $position->speed,
            'direccion' => $position->course,
            'time_device' => $position->device_time,
            'time_lima' => $deviceTime->format('Y-m-d H:i:s'),
            'valid' => $position->valid,
            'canal' => 'validaciones tecnicas',
            'tipo_validacion' => 'velocidad_excesiva',
            'umbral_superado' => 95,
            'diferencia' => $position->speed - 95,
        ];

        // Guardar en canal de validaciones técnicas
        // Aquí puedes implementar el guardado según tu sistema de canales
        // Por ejemplo, usando Redis, base de datos, logs, etc.
        \Log::channel('validaciones_tecnicas')->info('Velocidad excesiva detectada', $validacionData);
    }


    protected function getEngineStatus($position)
    {
        if (! isset($this->engine_sensor))
            $this->engine_sensor = $this->device->getEngineSensor();

        if ($this->engine_sensor)
            return $this->engine_sensor->getValue($position->other, false);

        return $position->speed > 0;
    }

    protected function getVirtualEngineHours()
    {
        $prevPosition = $this->getPrevPosition();

        if (!$prevPosition)
            return 0;

        $engineHours = $prevPosition->getVirtualEngineHours();

        $duration = strtotime($this->position->time) - strtotime($prevPosition->time);

        if ($duration < 1)
            return $engineHours;

        //skip if duration between positions is more then 5 mins
        $timeout = max(5, settings('main_settings.default_object_online_timeout')) * 60;
        if ($duration > $timeout)
            return $engineHours;

        if (! isset($this->engine_hours_sensor))
            $this->engine_hours_sensor = $this->device->getEngineHoursSensor();

        if ($this->engine_hours_sensor && $this->engine_hours_sensor->shown_value_by == 'logical') {
            $prevEngineStatus = $this->engine_hours_sensor->getValueParameters($prevPosition);
        } elseif ($this->isHistory($this->position->time)) {
            $prevEngineStatus = $this->getEngineStatus($prevPosition);
        } else {
            $prevEngineStatus = $this->device->traccar->engine_on_at > $this->device->traccar->engine_off_at;
        }

        if (! $prevEngineStatus)
            return $engineHours;

        return $engineHours + $duration;
    }

    protected function cacheAlerts($alerts)
    {
        $cacheCount = 0;
        /** @var \Tobuli\Entities\Alert $alert */
        foreach ($alerts as $alert) {
            $cached = Cache::store('array')->get("alert.{$alert->id}");

            if (!$cached)
                continue;

            if ($alert->updated_at > $cached->updated_at)
                continue;

            $cacheCount++;

            $pivot = $alert->pivot;
            $alert->setRelations($cached->getRelations());
            $alert->setRelation('pivot', $pivot);
        }

        $this->line("Cache count: $cacheCount");

        $alerts->loadMissing(['user', 'geofences', 'drivers', 'events_custom', 'zones']);

        foreach ($alerts as $alert) {
            Cache::store('array')->set("alert.{$alert->id}", $alert);
        }
    }

    /**
     * Modulo de Operaciones (control de vueltas). Misma forma que alerts():
     * el checker se construye una vez por lote y su primera llamada hace una
     * consulta indexada; sin fila de estado, el resto del lote no cuesta nada.
     * Las tramas atrasadas no mueven el estado: acumulan un recalculo que se
     * escribe en write().
     */
    protected function operations()
    {
        if (! OperationChecker::enabled())
            return;

        if (is_null($this->operationChecker))
            $this->operationChecker = new OperationChecker($this->device);

        if ($this->checkableAlerts() && ! $this->isHistory()) {
            $this->operationChecker->check($this->position, $this->device->positionTraccar());
        } else {
            $this->operationChecker->late($this->position);
        }
    }

    protected function alerts()
    {
        if (is_null($this->alertChecker)) {
            $start = microtime(true);

            $alerts = $this->device
                ->alerts()
                ->withPivot('started_at', 'fired_at', 'silenced_at', 'active_from', 'active_to')
                ->checkByPosition()
                ->enabled()
                ->active()
                ->get();

            $this->cacheAlerts($alerts);

            if ($count = count($alerts)) {
                $this->alertChecker = new Checker($this->device, $alerts);

                $this->line('Alerts: ' . count($alerts) . ' ' . $alerts->implode('type', ','));
            } else {
                $this->alertChecker = false;
            }

            $end = microtime(true);
            $this->line('Alerts getting time ' . round($end - $start, 5));
        }

        if ($this->alertChecker === false)
            return;

        $start = microtime(true);

        // reset device with new proterties as lat, lng and etc.
        $this->alertChecker->setDevice($this->device);

        $this->events = $this->alertChecker->check($this->position, $this->getPrevPosition());

        $end = microtime(true);
        $this->line('Alerts check time ' . round($end - $start, 5));
    }

    protected function checkableAlerts()
    {
        if (!$this->device->traccar)
            return false;

        if ($this->device->isExpired())
            return false;

        $timePosition = strtotime($this->position->time);
        $timeDevice = strtotime($this->device->traccar->getOriginal('time'));

        return $timePosition >= $timeDevice;
    }

    protected function setSensors()
    {
        $this->virtualOdometers = [];
        $sensorsValues = [];

        if ($this->device->sensors) {
            foreach ($this->device->sensors as &$sensor) {
                if ($sensor->type == 'odometer' && $sensor->shown_value_by === 'virtual_odometer') {
                    $this->virtualOdometers[] = $sensor->id;
                }

                $sensorValue = null;

                if ($sensor->isCounter()) {
                    if ($sensorValue = $sensor->getValueParameters($this->position))
                        $sensor->setCounter($sensorValue);

                    $sensorsValues[] = [
                        'id'  => $sensor->id,
                        'val' => $sensor->getCounter()
                    ];

                    continue;
                }

                if ($sensor->type == 'engine_hours' && $sensor->shown_value_by == 'logical') {
                    $logicalValue = $sensor->getValueParameters($this->position);

                    if (is_null($logicalValue) && $prevPosition = $this->getPrevPosition()) {
                        $logicalValue = $sensor->getValueParameters($prevPosition);
                    }

                    if (!is_null($logicalValue)) {
                        $sensorsValues[] = [
                            'id' => $sensor->id,
                            'val' => $logicalValue
                        ];
                    }

                    $engineHoursValue = $this->position->getParameter(Position::VIRTUAL_ENGINE_HOURS_KEY, 0) / 3600;

                    $sensor->setValue(round($engineHoursValue, 2), $this->position);

                    continue;
                }

                if ($sensor->isUpdatable()) {
                    $sensorValue = $sensor->getValue($this->position->other, false);
                    $sensor->setValue($sensorValue, $this->position);
                }

                if (! $sensor->isPositionValue())
                    continue;

                if ($this->isHistory()) {
                    $prevSensorValue = null;

                    if ($prevPosition = $this->getPrevPosition()) {
                        $prevSensorValue = $sensor->getValue($prevPosition->other, false);
                    }

                    $sensorValue = $sensor->getValue($this->position->other, false) ?? $prevSensorValue;
                } elseif (is_null($sensorValue)) {
                    $sensorValue = $sensor->getValue($this->position->other);
                }

                if (! is_null($sensorValue)) {
                    $sensorsValues[] = [
                        'id'  => $sensor->id,
                        'val' => $sensorValue
                    ];
                }
            }
        }

        if ($sensorsValues)
            $this->position->sensors_values = json_encode($sensorsValues);
    }

    protected function getRFIDs($position)
    {
        if (! isset($this->rfid_sensor))
            $this->rfid_sensor = $this->device->getRfidSensor();

        if ($this->rfid_sensor) {
            $rfid = $this->rfid_sensor->getValuePosition($position);
            return $rfid ? [$rfid] : null;
        }

        return $position->getRfids();
    }

    protected function setLbsService(): void
    {
        $settings = settings('main_settings.lbs');

        if (empty($settings['provider'])) {
            $this->lbsService = null;
            return;
        }

        try {
            $this->lbsService = LbsManager::createService($settings['provider'], $settings);
        } catch (\Exception $e) {
            $this->line('LBS init: ' . $e->getMessage());

            $this->lbsService = null;
        }
    }

    protected function setCurrentDriver($position): void
    {
        $rfids = $this->getRfids($position);

        if (!$rfids) {
            return;
        }

        $hash = md5(json_encode($rfids));

        if (!array_key_exists($hash, $this->drivers)) {
            $this->drivers[$hash] = UserDriver::whereIn('rfid', $rfids)->first();
        }

        $driver = $this->drivers[$hash];

        if ($driver) {
            if ($this->device->current_driver_id == $driver->id) {
                return;
            }

            $this->device->current_driver_id = $driver->id;
            $this->device->current_driver_rfid = $driver->rfid;

            $driver->changeDevice($this->device, null, $position->time, true);

            return;
        }

        if (!$this->resetDriverOnUnknownRfid) {
            return;
        }

        $rfid = Arr::first($rfids);

        if (!$this->device->current_driver_id && $this->device->current_driver_rfid == $rfid) {
            return;
        }

        $this->device->changeDriver(null, $rfid);
    }

    protected function setTraccarDevicePosition($position)
    {
        $this->device->traccar->lastValidLatitude = $position->latitude;
        $this->device->traccar->lastValidLongitude = $position->longitude;
        $this->device->traccar->altitude = $position->altitude;
        //$this->device->traccar->speed = $position->speed;
        $this->device->traccar->course = $position->course;


        $latest_positions = $this->device->traccar->latest_positions ? explode(';', $this->device->traccar->latest_positions) : [];

        if (! $latest_positions) {
            array_unshift($latest_positions, $position->latitude . '/' . $position->longitude);
        } else {
            list($lat, $lng) = explode('/', reset($latest_positions));

            $distance = getDistance($position->latitude, $position->longitude, $lat, $lng);

            if ($distance > self::MIN_DISTANCE)
                array_unshift($latest_positions, $position->latitude . '/' . $position->longitude);
        }

        $this->device->traccar->latest_positions = implode(';', array_slice($latest_positions, 0, 15));
    }

    protected function setHistoryRecalculation($position): void
    {
        if (!$this->recalculationDate || $position->time < $this->recalculationDate) {
            $this->recalculationDate = $position->time;
        }
    }

    protected function registerHistoryRecalculation(): void
    {
        if (!$this->recalculationDate) {
            return;
        }

        \DB::statement("
            INSERT INTO history_recalculations VALUES ({$this->device->id}, ?)
                ON DUPLICATE KEY 
                    UPDATE date = LEAST(date, VALUES(date))", [$this->recalculationDate]);

        $this->recalculationDate = null;
    }

    protected function updateOdometer(): void
    {
        if (!$this->virtualOdometers) {
            return;
        }

        if (!$this->odometerDistance) {
            return;
        }

        DeviceSensor::whereIn('id', $this->virtualOdometers)->update([
            'value' => \DB::raw("CAST(value AS DOUBLE) + $this->odometerDistance"),
        ]);

        $this->odometerDistance = 0;
    }

    protected function setTraccarDeviceData($position)
    {
        $this->device->traccar->time = $position->time;
        $this->device->traccar->server_time = $position->server_time;
        $this->device->traccar->updated_at = $position->server_time;
        $this->device->traccar->device_time = $position->device_time;
        $this->device->traccar->other = $position->other;
        $this->device->traccar->protocol = $position->protocol;
        $this->device->traccar->speed = $position->speed;

        if ($position->ack) {
            $this->device->traccar->speed = 0;
            $this->device->traccar->ack_time = $position->server_time;
        }
    }

    protected function setTraccarDeviceMovedAt($position)
    {
        if (!$this->isDeviceMovingAtPosition($position))
            return;

        if ($this->device->traccar->moved_at > $position->time)
            return;

        $this->device->traccar->moved_at = $position->time;
    }

    protected function setTraccarDeviceStopedAt($position)
    {
        if ($this->isDeviceMovingAtPosition($position))
            return;

        if ($this->device->traccar->stoped_at > $position->time)
            return;

        $this->device->traccar->stoped_at = $position->time;
    }

    protected function setTraccarDeviceParkEndAt($position)
    {
        if ($position->time < $this->device->traccar->stop_begin_at) {
            return;
        }

        if ($this->device->traccar->stoped_at > $this->device->traccar->moved_at) {
            return;
        }

        if ($this->device->traccar->parked_end_at > $this->device->traccar->stoped_at) {
            return;
        }

        // moving started earlier
        if (!($this->device->traccar->move_at > $this->device->traccar->move_begin_at)) {
            return;
        }

        $stopDuration = strtotime($position->time) - strtotime($this->device->traccar->stop_begin_at);

        if ($stopDuration >= self::PARKED_MIN_DURATION) {
            $this->device->traccar->parked_end_at = $position->time;

            $this->addDeviceTrip($position);
        }
    }

    protected function setTraccarDeviceMoveBeginAt($position)
    {
        //is already moving
        if ($this->device->traccar->move_begin_at > $this->device->traccar->stoped_at) {
            return;
        }

        //is position history
        if ($this->device->traccar->move_begin_at > $position->time) {
            return;
        }

        //is stoped now
        if (!$this->isDeviceMovingAtPosition($position))
            return;

        $this->device->traccar->move_begin_at = $position->time;
    }

    protected function setTraccarDeviceStopBeginAt($position)
    {
        //is already stoped
        if ($this->device->traccar->stop_begin_at > $this->device->traccar->moved_at) {
            return;
        }

        //is position history
        if ($this->device->traccar->stop_begin_at > $position->time) {
            return;
        }

        //is moving now
        if ($this->isDeviceMovingAtPosition($position)) {
            return;
        }

        $this->device->traccar->stop_begin_at = $position->time;
    }

    protected function setTraccarDeviceEngineAt($position)
    {
        $engineOn  = strtotime($this->device->traccar->engine_on_at);
        $engineOff = strtotime($this->device->traccar->engine_off_at);
        $time      = strtotime($position->time);

        // is history
        if ($time < $engineOn && $time < $engineOff)
            return;

        $status = $this->getEngineStatus($position);

        if (is_null($status))
            return;

        if ($status && $time > $engineOn) {
            $this->device->traccar->engine_on_at = $position->time;
        }

        if (!$status && $time > $engineOff) {
            $this->device->traccar->engine_off_at = $position->time;
        }

        if ($this->device->traccar->engine_on_at > $this->device->traccar->engine_off_at != $engineOn > $engineOff) {
            $this->device->traccar->engine_changed_at = $position->time;
        }
    }

    protected function wasDeviceMoving(): bool
    {
        return $this->device->traccar->moved_at > $this->device->traccar->stoped_at;
    }

    protected function isDeviceMovingAtPosition($position): bool
    {
        if (empty($position))
            return false;

        return $position->speed >= $this->device->min_moving_speed;
    }

    protected function addDeviceTrip($position): void
    {
        DB::table('device_trips')->insert([
            'device_id' => $this->device->id,
            'date'      => $position->time,
        ]);
    }

    protected function addPosition($position)
    {
        $this->positions[] = $position;

        $this->positions = Arr::sort($this->positions, function ($value) {
            return $value->time;
        });

        $this->resetPrevPosition();
    }

    protected function updatePosition($position)
    {
        $this->line('Updating last position...');

        // skip if new position
        if (! $position->id)
            return;

        // skip if position already in list
        if (array_filter($this->positions, function ($value) use ($position) {
            return $position->id == $value->id;
        }))
            return;

        $this->addPosition($position);
    }

    protected function resetPrevPosition()
    {
        $this->prevPosition = null;
    }

    protected function write()
    {
        $this->line('Writing:');
        $this->line('Positions ' . count($this->positions));
        $this->line('Events ' . count($this->events));

        $start = microtime(true);

        $this->beaconsPositionWriter->write($this->positions);
        $this->writePositions();
        $this->writeEvents();

        $this->registerHistoryRecalculation();
        $this->updateOdometer();

        if ($this->operationChecker)
            $this->operationChecker->flush();


        foreach ($this->device->sensors as $sensor) {
            $sensor->save();
        }

        if ($this->device->traccar) {
            $positionChanged = $this->device->traccar->isDirty(['lastValidLatitude', 'lastValidLongitude']);
            $engineChanged = $this->device->traccar->isDirty(['engine_changed_at']);

            $this->device->traccar->save();

            if ($positionChanged)
                event(new DevicePositionChanged($this->device));

            if ($engineChanged)
                event(new DeviceEngineChanged($this->device));
        }

        $this->device->save();

        $end = microtime(true);

        $this->line('Write time ' . ($end - $start));

        $this->forwards->send();
    }

    protected function writePositions()
    {
        if (! $this->positions)
            return;

        $data = [];

        foreach ($this->positions as $position) {
            if ($position->id) {
                $this->line('Saving updated position...');
                $position->save();
                continue;
            }

            $attributes = $position->attributesToArray();

            if ($position->getFillable()) {
                $attributes = array_intersect_key($attributes, array_flip($position->getFillable()));
            }

            if (empty($attributes['sensors_values'])) {
                $attributes['sensors_values'] = null;
            } elseif (is_array($attributes['sensors_values'])) {
                $attributes['sensors_values'] = json_encode($attributes['sensors_values']);
            }

            $data[] = $attributes;
        }

        $this->positions = [];

        $count = count($data);

        if (! $count)
            return;

        try {
            $this->writePositionData($data, $count > 1);
        } catch (\Exception $e) {
            if ($this->debug) {
                $this->line('Error positions write: ' . $e->getMessage());
            }

            if ($e->getCode() == '42S02') {
                $this->device->createPositionsTable();
                $this->writePositionData($data, $count > 1);
            } else {
                Bugsnag::notifyException($e);
            }
        }
    }

    protected function writePositionData($data, $multi)
    {
        if ($multi) {
            $this->device->positions()->insert($data);
            $lastPosition = $this->device->positions()->orderliness()->first();
            $this->device->traccar->latestPosition_id = $lastPosition->id;
        } else {
            $position = $this->device->positions()->create($data[0]);

            if (! $this->isHistory())
                $this->device->traccar->latestPosition_id = $position->id;
        }
    }

    protected function writeEvents()
    {
        if (! $this->events)
            return;

        $insertedPosition = $this->device->positions()->orderBy('time', 'desc')->first();

        if (! $insertedPosition) {
            $this->events = [];
            return;
        }

        $this->events = array_map(function ($event) use ($insertedPosition) {
            $event->position_id = $insertedPosition->id;
            return $event;
        }, $this->events);

        $this->eventWriteService->write($this->events);

        $this->events = [];
    }

    protected function getProtocolConfig($protocol, $key)
    {
        $config = \Illuminate\Support\Facades\Cache::store('array')->rememberForever("protocol.$protocol", function () use ($protocol) {
            //get parent protocol
            $parts = explode('-', $protocol, 2);

            return settings("protocols.{$parts[0]}");
        });

        if (empty($config))
            return null;

        return Arr::get($config, $key);
    }

    protected function isSkipableOsmand($data)
    {
        if (!config('addon.device_tracker_app_login'))
            return false;

        if ($data['protocol'] != 'osmand')
            return false;

        $protocol = $this->device->traccar->protocol ?? null;

        if (is_null($protocol))
            return false;

        if ($protocol == 'osmand')
            return false;

        return true;
    }

    protected function isValidPositionLatLng($position)
    {
        if (empty($position->latitude) && empty($position->longitude))
            return false;

        if ($position->latitude < -90)
            return false;

        if ($position->latitude > 90)
            return false;

        if ($position->longitude < -180)
            return false;

        if ($position->longitude > 180)
            return false;

        return true;
    }

    /**
     * Detecta salto de posición desde parada (jump from stop).
     *
     * Ocurre cuando el dispositivo estaba detenido (speed ≈ 0) y en el siguiente
     * reporte aparece a una distancia sospechosamente grande. Se detecta con dos criterios:
     *
     * 1) Distancia supera el umbral configurable 'from_stop_max_jump_meters' (default 150 m).
     *    Cualquier salto mayor desde reposo se considera anómalo.
     *
     * 2) Velocidad media del intervalo > velocidad actual reportada.
     *    Desde parada, la velocidad media debe ser ≤ velocidad final (aceleración gradual).
     *    Si avg_speed > current_speed el GPS saltó a una posición lejana sin
     *    movimiento real (teleportación), por eso se invalida la posición.
     *
     * Ejemplo del caso reportado:
     *   11:15:44 speed=0 → 11:16:44 speed=24kph, distancia=177.15m en 60s
     *   avg_speed = 10.6 kph < 24 kph (aceleración normal, solo se marca)
     *   Si fuera teleportación: avg >> current_speed → se invalida.
     */
    protected function detectJumpFromStop(float $distanceMeters, $lastValidPosition): void
    {
        if (!$lastValidPosition) {
            return;
        }

        // Solo aplica cuando la posición previa estaba en reposo
        $prevSpeed = floatval($lastValidPosition->speed);
        if ($prevSpeed > ($this->device->min_moving_speed ?? 3)) {
            return;
        }

        if ($distanceMeters <= 0) {
            return;
        }

        $timeGap = strtotime($this->position->time) - strtotime($lastValidPosition->time);
        if ($timeGap <= 0 || $timeGap > 300) {
            return;
        }

        $maxJumpMeters = (float) config('tobuli.from_stop_max_jump_meters', 150);
        $avgSpeedKph   = ($distanceMeters / $timeGap) * 3.6; // m/s → kph
        $currentSpeed  = floatval($this->position->speed);

        // Criterio 1: distancia supera el umbral configurable
        $jumpByDistance = $distanceMeters > $maxJumpMeters;

        // Criterio 2: avg_speed > current_speed cuando se arrancó desde 0
        //  (la velocidad media no puede superar, con margen razonable, la velocidad final
        //  en una aceleración desde reposo). El margen original (x1.1, sin tolerancia
        //  absoluta) invalidaba arranques normales: con reporte cada 30s, el ruido típico
        //  entre velocidad GPS instantánea y velocidad media calculada por distancia/tiempo
        //  ya supera ese 10% sin que haya ningún salto real (ej. 95m/30s=11.4 kph vs
        //  speed=10 kph reportado -> antes se invalidaba por solo 0.4 kph de diferencia).
        //  Se usa un multiplicador más laxo + un margen absoluto en kph para absorber ese
        //  ruido y solo invalidar cuando la diferencia es lo bastante grande como para ser
        //  una teleportación real.
        $avgSpeedMultiplier = (float) config('tobuli.from_stop_avg_speed_multiplier', 1.3);
        $avgSpeedMarginKph  = (float) config('tobuli.from_stop_avg_speed_margin_kph', 5);
        $jumpByAvgSpeed = $currentSpeed > 0 && $avgSpeedKph > ($currentSpeed * $avgSpeedMultiplier + $avgSpeedMarginKph);

        if (! $jumpByDistance && ! $jumpByAvgSpeed) {
            return;
        }

        $this->line(sprintf(
            'Jump from stop detectado: %.1fm en %ds (avg=%.1f kph, speed=%.1f kph) en %s',
            $distanceMeters,
            $timeGap,
            $avgSpeedKph,
            $currentSpeed,
            $this->position->time
        ));

        $this->position->setParameter('jump_from_stop', 'true');

        // Teleportación comprobada (avg_speed imposible): invalidar posición
        if ($jumpByAvgSpeed) {
            $this->position->valid = 0;
        }
    }

    /**
     * Detecta una solución GNSS corrupta (GNSS glitch).
     *
     * Con buena cobertura (33–36 satélites) el equipo puede entregar durante unos
     * segundos datos físicamente imposibles: velocidad alternando 4 → 123 → 4 km/h,
     * altitud de -1.963 a 19.489 m y saltos de cientos de metros en 2 s.
     * Ninguno de los filtros anteriores lo detecta (sat, max_speed, salto > 1 km...).
     *
     * Siempre se compara contra la ÚLTIMA POSICIÓN VÁLIDA y solo si tiene como
     * máximo 'max_age_seconds' de antigüedad (no afecta reanudaciones tras paradas
     * largas ni historial fuera de orden). Reglas en evaluateGnssGlitch().
     *
     * En modo sombra (enforce = false) solo marca el parámetro 'gnss_glitch' y
     * registra en el log 'validaciones_tecnicas'. Con enforce = true además invalida
     * la posición y restaura velocidad/altitud de la última válida, de modo que no
     * suma kilometraje ni dispara alertas (las alertas ignoran valid = 0).
     *
     * Caso reportado: CJN-824 (FTC927) 25/09/2026, 16 falsos excesos de 42–140 km/h.
     */
    protected function detectGnssGlitch($lastValidPosition): void
    {
        $cfg = (array) config('tobuli.gnss_glitch', []);

        if (empty($cfg['enabled']) || ! $lastValidPosition) {
            return;
        }

        $metrics = [];
        $reasons = self::evaluateGnssGlitch(
            [
                'time'      => $this->position->time,
                'speed'     => $this->position->speed,
                'altitude'  => $this->position->altitude,
                'latitude'  => $this->position->latitude,
                'longitude' => $this->position->longitude,
            ],
            [
                'time'      => $lastValidPosition->time,
                'speed'     => $lastValidPosition->speed,
                'altitude'  => $lastValidPosition->altitude,
                'latitude'  => $lastValidPosition->latitude,
                'longitude' => $lastValidPosition->longitude,
            ],
            $cfg,
            $metrics
        );

        $enforce = filter_var($cfg['enforce'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $logContext = [
            'device_id'           => $this->device->id,
            'imei'                => $this->device->imei,
            'plate_number'        => $this->device->plate_number,
            'time'                => $this->position->time,
            'lat'                 => $this->position->latitude,
            'lng'                 => $this->position->longitude,
            'speed'               => $this->position->speed,
            'altitude'            => $this->position->altitude,
            'last_valid_time'     => $lastValidPosition->time,
            'last_valid_speed'    => $lastValidPosition->speed,
            'last_valid_altitude' => $lastValidPosition->altitude,
            'dt'                  => $metrics['dt'] ?? null,
            'dAlt'                => $metrics['dAlt'] ?? null,
            'accel'               => $metrics['accel'] ?? null,
            'distM'               => $metrics['distM'] ?? null,
            'impliedKph'          => $metrics['impliedKph'] ?? null,
            'stationary'          => $metrics['stationary'] ?? false,
            'accelCorroborated'   => $metrics['accelCorroborated'] ?? false,
            'reasons'             => $reasons,
            'enforce'             => $enforce,
        ];

        if (empty($reasons)) {
            // Salto de altitud descartado por vehículo detenido: se registra para auditar en modo sombra
            if (! empty($metrics['stationary'])) {
                \Log::channel('validaciones_tecnicas')->info('GNSS glitch alt descartado (detenido)', $logContext);
            }

            // Aceleración "imposible" descartada porque el desplazamiento GPS real coincide
            // con la velocidad actual reportada: la velocidad ANTERIOR (last_valid_speed) es
            // la sospechosa, no esta posición. Se registra para auditar en modo sombra.
            if (! empty($metrics['accelCorroborated'])) {
                \Log::channel('validaciones_tecnicas')->info('GNSS glitch acc descartado (desplazamiento real coincide)', $logContext);
            }

            return;
        }

        $this->line(sprintf(
            'GNSS glitch detectado [%s]: speed=%.1f kph (última válida %.1f), dAlt=%.1fm, dist=%.1fm en %ds (implícita %.1f kph) en %s%s',
            implode('|', $reasons),
            floatval($this->position->speed),
            floatval($lastValidPosition->speed),
            $metrics['dAlt'] ?? 0,
            $metrics['distM'] ?? 0,
            $metrics['dt'] ?? 0,
            $metrics['impliedKph'] ?? 0,
            $this->position->time,
            $enforce ? '' : ' (modo sombra)'
        ));

        $this->position->setParameter('gnss_glitch', implode('|', $reasons));

        \Log::channel('validaciones_tecnicas')->warning('GNSS glitch detectado', $logContext);

        if (! $enforce) {
            return;
        }

        $this->position->valid = 0;
        $this->position->speed = floatval($lastValidPosition->speed);
        $this->position->altitude = $lastValidPosition->altitude;
    }

    /**
     * Reglas puras del filtro GNSS glitch (sin estado, testeable).
     *
     * $current / $lastValid: ['time', 'speed', 'altitude', 'latitude', 'longitude'].
     * Devuelve las razones detectadas ('alt', 'acc', 'tele'); vacío si la posición es plausible.
     * $metrics recibe los valores calculados (dt, dAlt, accel, distM, impliedKph) para el log.
     *
     * - alt:  |Δaltitud| > alt_min_jump_m y |Δaltitud|/dt > alt_max_rate_ms, salvo vehículo
     *         detenido (speed y última speed <= alt_stationary_speed_kph y distancia
     *         <= alt_stationary_max_dist_m); en ese caso $metrics['stationary'] = true.
     * - acc:  aceleración positiva > accel_max_kph_s y velocidad actual > accel_min_speed_kph.
     * - tele: distancia > tele_min_distance_m y velocidad implícita por la distancia
     *         > max(speed * tele_speed_factor, speed + tele_speed_margin).
     *
     * dt = max(dtRaw, 1): el equipo manda varios registros en el mismo segundo.
     */
    public static function evaluateGnssGlitch(array $current, array $lastValid, array $cfg, array &$metrics = []): array
    {
        $metrics = [];

        $dtRaw = strtotime($current['time']) - strtotime($lastValid['time']);

        if ($dtRaw < 0 || $dtRaw > (float) ($cfg['max_age_seconds'] ?? 30)) {
            return [];
        }

        $dt = max($dtRaw, 1);
        $speed = floatval($current['speed'] ?? 0);
        $lastSpeed = floatval($lastValid['speed'] ?? 0);

        $reasons = [];

        // Distancia con las coordenadas crudas (la usan la corroboración de 'alt' y la regla 'tele')
        $distM = getDistance(
            $current['latitude'] ?? null,
            $current['longitude'] ?? null,
            $lastValid['latitude'] ?? null,
            $lastValid['longitude'] ?? null
        ) * 1000;

        // Vehículo detenido: velocidad actual y última válida bajo el umbral, y sin desplazamiento real
        $stationarySpeed = (float) ($cfg['alt_stationary_speed_kph'] ?? 3);
        $isStationary = $speed <= $stationarySpeed
            && $lastSpeed <= $stationarySpeed
            && $distM <= (float) ($cfg['alt_stationary_max_dist_m'] ?? 10);

        // Velocidad implícita por el desplazamiento GPS real (la usan la corroboración de
        // 'acc' y la regla 'tele')
        $impliedKph = ($distM / $dt) * 3.6;

        // 1) Salto de altitud imposible
        $dAlt = null;
        $stationary = false;
        if (isset($current['altitude'], $lastValid['altitude'])) {
            $dAlt = abs(floatval($current['altitude']) - floatval($lastValid['altitude']));

            if ($dAlt > (float) ($cfg['alt_min_jump_m'] ?? 40) && ($dAlt / $dt) > (float) ($cfg['alt_max_rate_ms'] ?? 20)) {
                // Detenido: el salto de altitud no se considera glitch (heartbeat/keep-alive sin fix de
                // elevación). En particular altitude === 0 es el valor por defecto del equipo sin fix
                // completo: con el vehículo parado es una lectura de baja confianza, no un salto real.
                // En movimiento, altitude = 0 SÍ se evalúa para no ocultar glitches reales.
                if ($isStationary) {
                    $stationary = true;
                } else {
                    $reasons[] = 'alt';
                }
            }
        }

        // 2) Aceleración imposible (solo positiva; las frenadas no cuentan)
        //
        // Corroboración: si el desplazamiento GPS real (distM/impliedKph) ya es consistente
        // con la velocidad ACTUAL reportada, el vehículo de verdad recorrió esa distancia a
        // esa velocidad — el salto no es un problema de ESTA posición, sino de que la
        // velocidad ANTERIOR (last_valid_speed) no era confiable (caso muy frecuente en
        // producción: last_valid_speed = 0 justo antes, típicamente por una lectura con
        // pocos satélites que congela coordenadas y pone speed=0 sin invalidar la posición,
        // o el primer reporte del equipo tras arrancar). Marcar 'acc' aquí invalidaría la
        // posición CORRECTA (con enforce=true) y dejaría pasar el dato malo (el "0"
        // anterior) — justo al revés de lo que se busca.
        //
        // Solo se corrobora si hubo desplazamiento real (> alt_stationary_max_dist_m): si
        // casi no hay desplazamiento pese al salto de velocidad, NO se corrobora — ahí sí
        // hay contradicción real entre posición y velocidad (glitch genuino).
        $accel = ($speed - $lastSpeed) / $dt;
        $accelCorroborated = false;

        if ($accel > (float) ($cfg['accel_max_kph_s'] ?? 10) && $speed > (float) ($cfg['accel_min_speed_kph'] ?? 25)) {
            $tolerancePct = (float) ($cfg['accel_corroboration_tolerance_pct'] ?? 0.35);
            $tolerance = max($speed * $tolerancePct, 10);

            if ($distM > (float) ($cfg['alt_stationary_max_dist_m'] ?? 10) && abs($impliedKph - $speed) <= $tolerance) {
                $accelCorroborated = true;
            } else {
                $reasons[] = 'acc';
            }
        }

        // 3) Teleportación: la distancia recorrida no es compatible con la velocidad reportada
        $maxPlausibleKph = max(
            $speed * (float) ($cfg['tele_speed_factor'] ?? 2),
            $speed + (float) ($cfg['tele_speed_margin'] ?? 40)
        );

        if ($distM > (float) ($cfg['tele_min_distance_m'] ?? 50) && $impliedKph > $maxPlausibleKph) {
            $reasons[] = 'tele';
        }

        $metrics = [
            'dt'                => $dt,
            'dAlt'              => $dAlt === null ? null : round($dAlt, 1),
            'accel'             => round($accel, 2),
            'distM'             => round($distM, 1),
            'impliedKph'        => round($impliedKph, 1),
            'stationary'        => $stationary,
            'accelCorroborated' => $accelCorroborated,
        ];

        return $reasons;
    }

    /**
     * Registra (SOLO LOG, modo sombra) el evento nativo de exceso de velocidad en
     * geocerca que reporta el propio equipo Teltonika, con la duración exacta de
     * hardware entre el inicio y el fin del exceso. No dispara ni modifica ninguna
     * alerta — corre en paralelo al método actual de la plataforma
     * (GeofenceAlertCheck::checkOverspeedDuration(), que sigue siendo la única
     * fuente real de las alertas) para poder auditar si ambos coinciden antes de
     * decidir si el nativo se usa como fuente autoritativa.
     *
     * Semántica por modelo (config('tobuli.native_geofence_speed')):
     * - FTC927 (plataforma FT): AVL 157 = flag start(1)/stop(0) de exceso; AVL 155 =
     *   ID de geocerca configurado en el equipo (valor + 1).
     * - Familia FMB/FMC/FMU/FMM, incluido FMC920 (Codec8 clásico): cada geocerca
     *   tiene su propio AVL ID dedicado (zone_avl_map), con valor 0-3 por evento:
     *   0=salió de zona, 1=entró a zona, 2=fin de exceso, 3=inicio de exceso.
     *
     * IMPORTANTE: el "ID de geocerca" aquí es el número de geocerca configurado
     * DENTRO DEL EQUIPO (slot 1-50), no necesariamente el id de nuestra entidad
     * Geofence en la plataforma — no hay (todavía) una tabla que relacione uno con
     * el otro, así que la comparación contra checkOverspeedDuration() debe hacerse
     * manualmente por ahora cruzando el log con la configuración del dispositivo.
     */
    protected function detectNativeGeofenceSpeedEvent(): void
    {
        $cfg = (array) config('tobuli.native_geofence_speed', []);

        if (empty($cfg['enabled'])) {
            return;
        }

        $event = $this->position->getParameter('event');

        if ($event === null) {
            return;
        }

        $eventId = (int) $event;
        $isFtc = stripos((string) $this->device->device_model, (string) ($cfg['ftc_model_match'] ?? 'ftc')) !== false;

        $deviceZoneId = null;
        $eventType    = null; // 'start' | 'stop'

        if ($isFtc) {
            if ($eventId !== 157) {
                return;
            }

            $flag = $this->position->getParameter('io157');

            if ($flag === null) {
                return;
            }

            $eventType = ((int) $flag === 1) ? 'start' : 'stop';

            $rawZone = $this->position->getParameter('io155');
            $deviceZoneId = $rawZone !== null ? ((int) $rawZone + 1) : null;
        } else {
            $zoneMap = (array) ($cfg['zone_avl_map'] ?? []);

            if (! array_key_exists($eventId, $zoneMap)) {
                return;
            }

            $value = $this->position->getParameter('io' . $eventId);

            if ($value === null) {
                return;
            }

            $value = (int) $value;

            // 0 = salió de zona, 1 = entró a zona: no son eventos de velocidad
            if (! in_array($value, [2, 3], true)) {
                return;
            }

            $eventType    = ($value === 3) ? 'start' : 'stop';
            $deviceZoneId = $zoneMap[$eventId];
        }

        $positionTime = strtotime($this->position->time);
        $cacheKey     = 'native_geofence_speed_start_' . $this->device->id . '_' . $deviceZoneId;
        $maxGap       = (int) config('tobuli.overspeed_tracking_max_gap', 300);

        $logBase = [
            'device_id'      => $this->device->id,
            'imei'           => $this->device->imei,
            'plate_number'   => $this->device->plate_number,
            'device_model'   => $this->device->device_model,
            'device_zone_id' => $deviceZoneId,
            'event_type'     => $eventType,
            'time'           => $this->position->time,
            'speed'          => $this->position->speed,
        ];

        if ($eventType === 'start') {
            Cache::put($cacheKey, $positionTime, now()->addHours(24));

            \Log::channel('validaciones_tecnicas')->info('Exceso nativo en geocerca: inicio', $logBase);

            return;
        }

        // $eventType === 'stop'
        $startTime = Cache::get($cacheKey);
        Cache::forget($cacheKey);

        if (! $startTime || $positionTime < $startTime) {
            \Log::channel('validaciones_tecnicas')->info(
                'Exceso nativo en geocerca: fin sin inicio previo registrado (se descarta)',
                $logBase
            );

            return;
        }

        $nativeDuration = $positionTime - $startTime;

        if ($nativeDuration > $maxGap) {
            \Log::channel('validaciones_tecnicas')->info(
                'Exceso nativo en geocerca: fin descartado por gap mayor a overspeed_tracking_max_gap',
                $logBase + ['native_duration' => $nativeDuration, 'max_gap' => $maxGap]
            );

            return;
        }

        \Log::channel('validaciones_tecnicas')->warning(
            'Exceso nativo en geocerca: fin (comparar manualmente con checkOverspeedDuration())',
            $logBase + ['native_duration' => $nativeDuration]
        );
    }

    /**
     * Detecta y corrige velocidad fantasma (ghost speed):
     * El equipo reporta velocidad > 0 pero la posición no cambió (distance = 0)
     * y la ignición está encendida. Esto ocurre con firmware Teltonika cuando
     * el vehículo está detenido con motor encendido (di1 = 1).
     */
    protected function correctGhostSpeed(float $distance): void
    {
        // Solo aplica cuando no hay desplazamiento real pero se reporta velocidad significativa
        if ($distance > 0 || $this->position->speed <= 5) {
            return;
        }

        // El problema ocurre específicamente con ignición encendida
        $ignition = filter_var($this->position->getParameter('ignition'), FILTER_VALIDATE_BOOLEAN);

        if (!$ignition) {
            return;
        }

        $this->line(
            'Ghost speed detectado: velocidad=' . $this->position->speed . 'kph corregida a 0, posición sin cambio en ' . $this->position->time
        );

        $this->position->speed = 0;
        $this->position->setParameter('ghost_speed', 'true');
    }

    /**
     * DIAGNOSTICO TEMPORAL (caso DOUT1 / IMEI 860693084599456).
     * Vuelca TODO lo que llega desde Traccar/Redis para este equipo,
     * antes de cualquier filtro, para poder ver la posicion exacta
     * (lat/lon/hora) en la que aparece DOUT1 activo, y detectar si viene
     * algun atributo/evento que el resto del pipeline esta ignorando.
     * Quitar la llamada en proccess() cuando ya no se necesite.
     */
    protected function debugDoutTrace(array $data): void
    {
        $targetImei = '860693084599456';

        if (($data['imei'] ?? null) != $targetImei) {
            return;
        }

        $attributes = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];

        $relevant = [];
        foreach ($attributes as $key => $value) {
            $lower = strtolower((string) $key);
            if (
                str_contains($lower, 'out')
                || str_contains($lower, 'in1')
                || str_contains($lower, 'adc')
                || $lower === 'io9'
                || $lower === 'io841'
                || str_contains($lower, 'event')
                || str_contains($lower, 'alarm')
            ) {
                $relevant[$key] = $value;
            }
        }

        $outActive = false;
        foreach ($relevant as $key => $value) {
            $lower = strtolower((string) $key);
            if (
                in_array($lower, ['out1', 'dout1'], true)
                && ($value === true || $value === 1 || $value === '1' || $value === 'true')
            ) {
                $outActive = true;
            }
        }

        $line = sprintf(
            "[%s] time=%s lat=%s lon=%s speed=%s course=%s OUT1_ACTIVO=%s relevantes=%s | TODOS_LOS_ATRIBUTOS=%s\n",
            date('Y-m-d H:i:s'),
            $data['time'] ?? 'N/A',
            $data['latitude'] ?? 'N/A',
            $data['longitude'] ?? 'N/A',
            $data['speed'] ?? 'N/A',
            $data['course'] ?? 'N/A',
            $outActive ? 'SI <-----' : 'no',
            json_encode($relevant),
            json_encode($attributes)
        );

        file_put_contents(storage_path('logs/dout_trace_' . $targetImei . '.log'), $line, FILE_APPEND);
    }
}
