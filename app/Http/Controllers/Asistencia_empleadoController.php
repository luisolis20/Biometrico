<?php

namespace App\Http\Controllers;

use App\Models\Asistencia_empleado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

class Asistencia_empleadoController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {}

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request) {}

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id) {}

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id) {}

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
    public function checkLocal(Request $request)
    {
        $ci_empleado = $request->ci_empleado;
        $beginTime = $request->beginTime;
        $endTime = $request->endTime;

        $data = Asistencia_empleado::where('ci_empleado', $ci_empleado)
            ->whereBetween('fecha', [$beginTime, $endTime])
            ->get();

        $exists = $data->isNotEmpty();

        return response()->json([
            'exists' => $exists,
            'data'   => $data // Enviamos la data al frontend
        ]);
    }

    public function syncAttendance(Request $request)
    {
        $ci_empleado = $request->ci_empleado;
        $marcacionesHC = $request->marcaciones ?? [];

        foreach ($marcacionesHC as $hc) {
            // 1. Normalizar la fecha del registro
            $fecha = $this->parseHikCentralDate($hc['fecha'] ?? null);
            if (!$fecha) {
                continue;
            }

            // Función auxiliar para normalizar cualquier hora (TIME o DATETIME) a 'Y-m-d H:i:s' con la fecha del registro
            $normalizarHora = function ($hora) use ($fecha) {
                return $this->parseHikCentralDateTime($hora, $fecha);
            };

            // 2. Normalizar todas las horas de HikCentral antes de operar con ellas
            $hcHoraEntrada         = $normalizarHora($hc['hora_entrada'] ?? null);
            $hcHoraAlmuerzoSalida  = $normalizarHora($hc['hora_almuerzo_salida'] ?? null);
            $hcHoraAlmuerzoEntrada = $normalizarHora($hc['hora_almuerzo_entrada'] ?? null);
            $hcHoraSalida          = $normalizarHora($hc['hora_salida'] ?? null);

            // 3. Consultar registro local en BD PRIMERO para tener contexto de la App
            $local = Asistencia_empleado::where('ci_empleado', $ci_empleado)
                ->where('fecha', $fecha)
                ->first();

            $localEntradaNorm   = $local ? $normalizarHora($local->hora_entrada) : null;
            $localSalBreakNorm  = $local ? $normalizarHora($local->hora_almuerzo_salida) : null;
            $localEntBreakNorm  = $local ? $normalizarHora($local->hora_almuerzo_entrada) : null;
            $localSalidaNorm    = $local ? $normalizarHora($local->hora_salida) : null;

            // --- INTELIGENCIA HÍBRIDA DEL BREAK ---
            // Si HikCentral solo trajo una marcación en el rango de break (el frontend la envía en hora_almuerzo_salida)
            if ($hcHoraAlmuerzoSalida && !$hcHoraAlmuerzoEntrada) {
                $unicaMarcacionBreak = $hcHoraAlmuerzoSalida;
                $hcHoraAlmuerzoSalida = null;

                if ($localSalBreakNorm) {
                    // Si la App ya registró la salida, y esta de HC es posterior, HC es el Regreso (Entrada)
                    if (strtotime($unicaMarcacionBreak) > strtotime($localSalBreakNorm)) {
                        $hcHoraAlmuerzoEntrada = $unicaMarcacionBreak;
                    } else {
                        $hcHoraAlmuerzoSalida = $unicaMarcacionBreak;
                    }
                } elseif ($localEntBreakNorm && !$localSalBreakNorm) {
                    // Si la App registró el regreso pero falta la salida, y esta de HC es anterior, HC es la Salida
                    if (strtotime($unicaMarcacionBreak) < strtotime($localEntBreakNorm)) {
                        $hcHoraAlmuerzoSalida = $unicaMarcacionBreak;
                    } else {
                        $hcHoraAlmuerzoEntrada = $unicaMarcacionBreak;
                    }
                } else {
                    // Si la BD está vacía en almuerzo, asumimos que es la Salida
                    $hcHoraAlmuerzoSalida = $unicaMarcacionBreak;
                }
            }

            // --- VALIDACIONES DE REGLA DE 20 MINUTOS DEL BREAK (TOLERANCIA 1140s) ---
            if ($hcHoraAlmuerzoEntrada) {
                $soloHora = Carbon::parse($hcHoraAlmuerzoEntrada)->format('H:i:s');
                if ($soloHora >= '15:00:00' || ($hcHoraSalida && $hcHoraAlmuerzoEntrada === $hcHoraSalida)) {
                    $hcHoraAlmuerzoEntrada = null;
                }

                if ($hcHoraAlmuerzoEntrada) {
                    $salidaRefStr = $this->getEarliest($localSalBreakNorm, $hcHoraAlmuerzoSalida);

                    if ($salidaRefStr) {
                        $salidaRef = Carbon::parse($salidaRefStr);
                        $segundosTranscurridos = $salidaRef->diffInSeconds(Carbon::parse($hcHoraAlmuerzoEntrada), false);
                        if ($segundosTranscurridos < 1140) {
                            $hcHoraAlmuerzoEntrada = null;
                        }
                    }
                }
            }

            $tieneMarcacionesHC = $hcHoraEntrada || $hcHoraSalida || $hcHoraAlmuerzoEntrada || $hcHoraAlmuerzoSalida;

            // Evitar crear filas vacías si no existe registro local ni marcaciones válidas de HC
            if (!$local && !$tieneMarcacionesHC) {
                continue;
            }

            // 4. Actualización o Creación en BD Local
            if ($local) {
                $haCambiado = false;

                // --- Entrada (la más temprana) ---
                if ($hcHoraEntrada || $localEntradaNorm) {
                    $horaNuevaStr = $this->getEarliest($localEntradaNorm, $hcHoraEntrada);
                    if ($localEntradaNorm !== $horaNuevaStr || $local->sync_e_hc == 0) {
                        $local->hora_entrada = $horaNuevaStr;
                        $local->sync_e_hc = 1;
                        $haCambiado = true;
                    }
                }

                // --- Salida Almuerzo (la más temprana) ---
                if ($hcHoraAlmuerzoSalida || $localSalBreakNorm) {
                    $horaNuevaStr = $this->getEarliest($localSalBreakNorm, $hcHoraAlmuerzoSalida);
                    if ($localSalBreakNorm !== $horaNuevaStr || $local->sync_sal_hc == 0) {
                        $local->hora_almuerzo_salida = $horaNuevaStr;
                        $local->sync_sal_hc = 1;
                        $haCambiado = true;
                    }
                }

                // --- Entrada Almuerzo (la más temprana) ---
                if ($hcHoraAlmuerzoEntrada || $localEntBreakNorm) {
                    $horaNuevaStr = $this->getEarliest($localEntBreakNorm, $hcHoraAlmuerzoEntrada);
                    if ($localEntBreakNorm !== $horaNuevaStr || $local->sync_eal_hc == 0) {
                        $local->hora_almuerzo_entrada = $horaNuevaStr;
                        $local->sync_eal_hc = 1;
                        $haCambiado = true;
                    }
                }

                // --- Salida Final (la última) ---
                if ($hcHoraSalida || $localSalidaNorm) {
                    $horaNuevaStr = $this->getLatest($localSalidaNorm, $hcHoraSalida);
                    if ($localSalidaNorm !== $horaNuevaStr || $local->sync_sa_hc == 0) {
                        $local->hora_salida = $horaNuevaStr;
                        $local->sync_sa_hc = 1;
                        $haCambiado = true;
                    }
                }

                // --- Estado ---
                if ($local->estado_asistencia !== 'Normal') {
                    $local->estado_asistencia = 'Normal';
                    $haCambiado = true;
                }

                if ($haCambiado) {
                    $local->save();
                }
            } else {
                // Registrar nueva marcación si no existe en BD
                Asistencia_empleado::create([
                    'ci_empleado'           => $ci_empleado,
                    'fecha'                 => $fecha,
                    'hora_entrada'          => $hcHoraEntrada,
                    'sync_e_hc'             => $hcHoraEntrada ? 1 : 0,
                    'hora_almuerzo_salida'  => $hcHoraAlmuerzoSalida,
                    'sync_sal_hc'           => $hcHoraAlmuerzoSalida ? 1 : 0,
                    'hora_almuerzo_entrada' => $hcHoraAlmuerzoEntrada,
                    'sync_eal_hc'           => $hcHoraAlmuerzoEntrada ? 1 : 0,
                    'hora_salida'           => $hcHoraSalida,
                    'sync_sa_hc'            => $hcHoraSalida ? 1 : 0,
                    'ip_marcacion'          => '190.15.134.93',
                    'campus'                => 'Campus Nuevos Horizontes - SITU',
                    'estado_asistencia'     => 'Normal',
                ]);
            }
        }

        // 5. Convertir beginTime y endTime que vienen de HikCentral para que la consulta no falle
        $begin = $this->parseHikCentralDate($request->beginTime);
        $end = $this->parseHikCentralDate($request->endTime);

        // Retornar los datos finales combinados/actualizados de la base de datos
        $datosFinales = Asistencia_empleado::where('ci_empleado', $ci_empleado)
            ->whereBetween('fecha', [$begin, $end])
            ->orderBy('fecha', 'asc')
            ->get();

        return response()->json($datosFinales);
    }
    private function parseHikCentralDate($dateStr)
    {
        if (!$dateStr || blank($dateStr) || str_contains($dateStr, '0000-00-00')) {
            return null;
        }

        try {
            if (str_contains($dateStr, '/')) {
                $dt = Carbon::createFromFormat('d/m/Y', $dateStr);
            } else {
                $dt = Carbon::parse($dateStr);
            }

            if ($dt->year < 2000) {
                return null;
            }

            return $dt->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Convierte horas ("HH:mm:ss") o timestamps ISO 8601 a Y-m-d H:i:s (MySQL DATETIME)
     * usando $fecha como base cuando el string no incluye fecha.
     */
    private function parseHikCentralDateTime($timeStr, $fecha = null)
    {
        if (!$timeStr || blank($timeStr) || str_contains($timeStr, '0000-00-00')) {
            return null;
        }

        try {
            $timeTrim = trim($timeStr);

            // Si viene solo la hora (ej. "07:54:39") y tenemos $fecha, los combinamos
            if ($fecha && strlen($timeTrim) <= 8 && !str_contains($timeTrim, '-')) {
                $dt = Carbon::parse("$fecha $timeTrim");
            } else {
                $dt = Carbon::parse($timeTrim);
            }

            if ($dt->year < 2000) {
                return null;
            }

            return $dt->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return null;
        }
    }

    // Función auxiliar para obtener la hora más temprana
    private function getEarliest($time1, $time2)
    {
        if (empty($time1)) return $time2;
        if (empty($time2)) return $time1;

        return (strtotime($time1) < strtotime($time2)) ? $time1 : $time2;
    }

    // Función auxiliar para obtener la última hora (más tardía)
    private function getLatest($time1, $time2)
    {
        if (empty($time1)) return $time2;
        if (empty($time2)) return $time1;

        return (strtotime($time1) > strtotime($time2)) ? $time1 : $time2;
    }
}
