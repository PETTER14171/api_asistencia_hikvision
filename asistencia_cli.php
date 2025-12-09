<?php
/**
 * asistencia_cli.php
 *
 * Uso:
 *   php asistencia_cli.php entrada.csv salida.csv
 *
 * CSV de entrada (ejemplo):
 *   employee_no,fecha
 *   0001,2025-11-01
 *   0016,2025-11-01
 *
 * CSV de salida:
 *   employee_no,fecha,nombre_completo,hora_entrada,hora_salida
 *
 * Requisitos:
 *   - PHP con cURL habilitado.
 *   - Conectividad IP desde tu PC al biométrico Hikvision.
 */

/* =======================
 * CONFIGURACIÓN
 * ======================= */

const HIK_IP       = '192.168.1.41';   // SOLO IP o hostname, SIN http://
const HIK_USER     = 'admin';
const HIK_PASSWORD = 'TH@Bio25!';
const USE_HTTPS    = false;            // true si usas https

// Zona horaria LOCAL del checador y de tu reporte
date_default_timezone_set('America/Mexico_City');

/**
 * Lanza una petición POST /ISAPI/AccessControl/AcsEvent?format=json
 * usando el cuerpo correcto AcsEventCond.
 *
 * IMPORTANTE:
 * - Aquí SÍ filtramos por employeeNoString (como en la versión que sí respondía).
 *
 * @param string      $startTime    "YYYY-MM-DDTHH:MM:SS"
 * @param string      $endTime      "YYYY-MM-DDTHH:MM:SS"
 * @param string|null $employeeNo   filtrar por employeeNoString
 * @return array|null               Array decodificado o null si falla
 */
function hikvision_search_events(string $startTime, string $endTime, ?string $employeeNo = null): ?array
{
    $scheme = USE_HTTPS ? 'https' : 'http';
    $url    = sprintf('%s://%s/ISAPI/AccessControl/AcsEvent?format=json', $scheme, HIK_IP);

    $body = [
        'AcsEventCond' => [
            'searchID'             => 'cli-' . date('YmdHis'),
            'searchResultPosition' => 0,
            'maxResults'           => 3000,
            'major'                => 5,
            'minor'                => 0,
            'startTime'            => $startTime . '-06:00',
            'endTime'              => $endTime . '-06:00',
            'isAttendanceInfo'     => true,
            'hasRecordInfo'        => true,
        ],
    ];

    if ($employeeNo !== null && $employeeNo !== '') {
        $body['AcsEventCond']['employeeNoString'] = $employeeNo;
    }

    $jsonBody = json_encode($body, JSON_UNESCAPED_SLASHES);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => 'POST',
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => $jsonBody,
        CURLOPT_HTTPAUTH       => CURLAUTH_DIGEST | CURLAUTH_BASIC,
        CURLOPT_USERPWD        => HIK_USER . ':' . HIK_PASSWORD,
        CURLOPT_TIMEOUT        => 20,
    ]);

    if (USE_HTTPS) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    $response = curl_exec($ch);

    if ($response === false) {
        fwrite(STDERR, "Error cURL: " . curl_error($ch) . PHP_EOL);
        curl_close($ch);
        return null;
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300) {
        fwrite(STDERR, "Respuesta HTTP no exitosa: $httpCode" . PHP_EOL);
        // fwrite(STDERR, "Respuesta: $response" . PHP_EOL); // descomenta si quieres ver el JSON de error
        return null;
    }

    $data = json_decode($response, true);
    if ($data === null) {
        fwrite(STDERR, "No se pudo decodificar JSON de la respuesta ISAPI" . PHP_EOL);
        return null;
    }

    return $data;
}

/**
 * Devuelve [nombre, horaEntrada, horaSalida] para un empleado y una fecha.
 *
 * Lógica:
 * - Pedimos al checador eventos para ese empleado y ese rango de día.
 * - Recorremos todos los eventos que regresan.
 * - Convertimos su campo time a zona horaria America/Mexico_City.
 * - Solo nos quedamos con los eventos cuyo día local (Y-m-d) == $fecha.
 * - Ordenamos por timestamp local y tomamos:
 *      - primero -> hora_entrada
 *      - último  -> hora_salida
 *
 * @param string $employeeNo  Número de empleado tal como viene en el CSV (ej. 0001, 0016)
 * @param string $fecha       YYYY-MM-DD
 * @return array [string|null, string|null, string|null]
 */
function obtener_asistencia_dia(string $employeeNo, string $fecha): array
{
    // Zona horaria local
    $tzLocal = new DateTimeZone('America/Mexico_City');

    // Fecha objetivo
    $targetDate = new DateTime($fecha . ' 00:00:00', $tzLocal);

    // Ampliamos el rango para evitar problemas de offset
    $start = clone $targetDate;
    $start->modify('-1 day');              // día anterior 00:00
    $end = clone $targetDate;
    $end->modify('+1 day 23:59:59');       // día siguiente 23:59:59

    $startTime = $start->format('Y-m-d\TH:i:s');
    $endTime   = $end->format('Y-m-d\TH:i:s');

    // Importante: aquí sigues enviando $employeeNo como employeeNoString,
    // tal como en la versión que SÍ regresaba eventos.
    $data = hikvision_search_events($startTime, $endTime, $employeeNo);

    if ($data === null || !isset($data['AcsEvent']['InfoList'])) {
        return [null, null, null];
    }

    $infoList = $data['AcsEvent']['InfoList'];

    // Normalizar por si viene un solo objeto
    if (!is_array($infoList)) {
        return [null, null, null];
    }
    if (array_keys($infoList) !== range(0, count($infoList) - 1)) {
        $infoList = [$infoList];
    }

    $eventosDia = [];

    foreach ($infoList as $ev) {
        $evTimeStr = $ev['time'] ?? null;
        if (!$evTimeStr) {
            continue;
        }

        try {
            $dt = new DateTime($evTimeStr); // respeta offset que mande el equipo
        } catch (Exception $e) {
            continue;
        }

        // Lo pasamos a hora local del checador
        $dt->setTimezone($tzLocal);

        // Día local
        $diaLocal = $dt->format('Y-m-d');
        if ($diaLocal !== $fecha) {
            // Solo nos quedamos con eventos que localmente caen en $fecha
            continue;
        }

        $eventosDia[] = [
            'name' => $ev['name'] ?? null,
            'dt'   => $dt,
            'ts'   => $dt->getTimestamp(),
        ];
    }

    if (empty($eventosDia)) {
        return [null, null, null];
    }

    // Ordenamos por hora local ascendente
    usort($eventosDia, function ($a, $b) {
        return $a['ts'] <=> $b['ts'];
    });

    $primero = $eventosDia[0];
    $ultimo  = $eventosDia[count($eventosDia) - 1];

    $nombre      = $primero['name'] ?? null;
    $horaEntrada = $primero['dt']->format('H:i:s');
    $horaSalida  = $ultimo['dt']->format('H:i:s');

    return [$nombre, $horaEntrada, $horaSalida];
}

/**
 * Lee el CSV de entrada y genera el CSV de salida.
 *
 * @param string $inputPath
 * @param string $outputPath
 */
function procesar_archivos(string $inputPath, string $outputPath): void
{
    if (!is_file($inputPath)) {
        fwrite(STDERR, "No se encontró el archivo de entrada: $inputPath" . PHP_EOL);
        exit(1);
    }

    $fhIn = fopen($inputPath, 'r');
    if ($fhIn === false) {
        fwrite(STDERR, "No se pudo abrir el archivo de entrada." . PHP_EOL);
        exit(1);
    }

    $fhOut = fopen($outputPath, 'w');
    if ($fhOut === false) {
        fclose($fhIn);
        fwrite(STDERR, "No se pudo crear el archivo de salida." . PHP_EOL);
        exit(1);
    }

    // Encabezados del CSV de salida
    fputcsv(
        $fhOut,
        ['employee_no', 'fecha', 'nombre_completo', 'hora_entrada', 'hora_salida'],
        ',',
        '"',
        '\\'
    );

    $lineNumber = 0;
    $rows       = [];

    while (($data = fgetcsv($fhIn, 0, ',', '"', '\\')) !== false) {
        $lineNumber++;

        if (count($data) === 0 || (count($data) === 1 && trim($data[0]) === '')) {
            continue;
        }

        // Detectar encabezado en la primera línea
        if ($lineNumber === 1) {
            $lower = array_map('strtolower', $data);
            if (in_array('employee_no', $lower, true) || in_array('fecha', $lower, true)) {
                fwrite(STDOUT, "Detectado encabezado en la primera línea, se omite." . PHP_EOL);
                continue;
            }
        }

        $employeeNo = trim($data[0] ?? '');
        $fecha      = trim($data[1] ?? '');

        if ($employeeNo === '' || $fecha === '') {
            continue;
        }

        $rows[] = [$employeeNo, $fecha];
    }

    fclose($fhIn);

    $total = count($rows);
    if ($total === 0) {
        fwrite(STDERR, "No se encontraron filas válidas en el CSV." . PHP_EOL);
        fclose($fhOut);
        exit(1);
    }

    $i = 0;
    foreach ($rows as [$employeeNo, $fecha]) {
        $i++;
        fwrite(STDOUT, "[{$i}/{$total}] Procesando empleado {$employeeNo} fecha {$fecha}..." . PHP_EOL);

        [$nombre, $horaEntrada, $horaSalida] = obtener_asistencia_dia($employeeNo, $fecha);

        fputcsv(
            $fhOut,
            [
                $employeeNo,
                $fecha,
                $nombre ?? '',
                $horaEntrada ?? '',
                $horaSalida ?? ''
            ],
            ',',
            '"',
            '\\'
        );
    }

    fclose($fhOut);
    fwrite(STDOUT, "Proceso completado. Archivo generado: {$outputPath}" . PHP_EOL);
}

/* =======================
 * FLUJO PRINCIPAL (CLI)
 * ======================= */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "Este script está pensado para ejecutarse en CLI (php asistencia_cli.php ...)\n");
    exit(1);
}

if ($argc < 3) {
    fwrite(STDERR, "Uso: php {$argv[0]} entrada.csv salida.csv" . PHP_EOL);
    exit(1);
}

$inputPath  = $argv[1];
$outputPath = $argv[2];

procesar_archivos($inputPath, $outputPath);
