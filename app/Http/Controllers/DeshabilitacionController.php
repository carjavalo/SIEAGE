<?php

namespace App\Http\Controllers;

use App\Support\Alcance;
use App\Support\AniosLectivos;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Deshabilitar a un estudiante en el año en curso (perdió el año, se retiró,
 * fue trasladado u otro motivo) y volver a habilitarlo si fue un error. Cada
 * cambio queda en novedades_matricula con su razón y quién lo hizo.
 *
 * También en el año planeado (?anio=2027, después de promover): así la secretaría
 * deshabilita a quienes no continúan el año siguiente sin tocar el que está en curso.
 *
 * Sea cual sea el motivo, la matrícula queda «retirado» con la fecha del retiro:
 * así cuenta como retirado en todas partes (la lista, el informe y la «R» del
 * libro Excel). El motivo queda escrito al comienzo de la razón y, si perdió el
 * año, también en el resultado.
 */
class DeshabilitacionController extends Controller
{
    /** Motivo elegido en el formulario → cómo se anota delante de la razón. */
    public const MOTIVOS = [
        'perdio' => 'Perdió el año',
        'retiro' => 'Se retiró de la institución',
        'traslado' => 'Trasladado',
        'otro' => 'Otro motivo',
    ];

    private const MENSAJES = [
        'razon.required' => 'Escribe la razón.',
        'razon.min' => 'Cuéntalo con un poco más de detalle (mínimo :min caracteres).',
        'razon.max' => 'Máximo :max caracteres.',
        'motivo.required' => 'Elige el motivo.',
        'motivo.in' => 'Elige el motivo.',
        'fecha.required' => 'Indica la fecha.',
        'fecha.date_format' => 'Escribe una fecha válida.',
        'fecha.before_or_equal' => 'La fecha no puede ser futura.',
    ];

    public function deshabilitar(Request $request, int $estudiante): RedirectResponse
    {
        $datos = $request->validate([
            'motivo' => ['required', Rule::in(array_keys(self::MOTIVOS))],
            'razon' => ['required', 'string', 'min:5', 'max:500'],
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'anio' => ['nullable', 'integer'],
        ], self::MENSAJES);

        $matricula = $this->matricula($estudiante, $datos['anio'] ?? null);
        if ($matricula->estado !== 'activo') {
            throw ValidationException::withMessages(['razon' => "El estudiante ya no está activo en {$matricula->anio}."]);
        }
        // El año planeado todavía no empieza: no se pierde. Se marca en el año en curso.
        if ($matricula->estado_anio === 'planeado' && $datos['motivo'] === 'perdio') {
            throw ValidationException::withMessages(['motivo' => 'Que perdió el año se marca en '.($matricula->anio - 1).": {$matricula->anio} todavía no empieza."]);
        }

        $estado = 'retirado';
        // «Se retiró» es lo que dice el estado; los demás motivos se anotan antes de la razón.
        $razon = ($datos['motivo'] === 'retiro' ? '' : self::MOTIVOS[$datos['motivo']].': ').trim($datos['razon']);

        $quitadas = DB::transaction(function () use ($request, $matricula, $estado, $razon, $datos) {
            DB::table('matriculas')->where('id', $matricula->id)->update([
                'estado' => $estado,
                'resultado' => $datos['motivo'] === 'perdio' ? 'reprobado' : null,
                'fecha_retiro' => $datos['fecha'],
                'motivo_retiro' => $razon,
                'deshabilitado_por' => $request->user()->id,
                'deshabilitado_en' => now(),
                'updated_at' => now(),
            ]);
            $this->anotar($request, $matricula, 'deshabilitada', $estado, $razon, $datos['fecha']);

            // Si ya lo habían promovido al año siguiente, esa matrícula planeada sobra
            // (deshabilitado en el año planeado, no hay otra después).
            return DB::table('matriculas')
                ->where('estudiante_id', $matricula->estudiante_id)
                ->whereIn('anio_lectivo_id', DB::table('anios_lectivos')->where('estado', 'planeado')->where('anio', '>', $matricula->anio)->select('id'))
                ->delete();
        });

        $fecha = CarbonImmutable::parse($datos['fecha'])->format('d/m/Y');

        return back()->with('success', "Quedó como retirado desde el {$fecha} ({$this->minuscula(self::MOTIVOS[$datos['motivo']])}).".($quitadas ? ' Se quitó su matrícula del año siguiente.' : ''));
    }

    private function minuscula(string $texto): string
    {
        return mb_strtolower(mb_substr($texto, 0, 1)).mb_substr($texto, 1);
    }

    public function habilitar(Request $request, int $estudiante): RedirectResponse
    {
        $datos = $request->validate([
            'razon' => ['required', 'string', 'min:5', 'max:500'],
            'anio' => ['nullable', 'integer'],
        ], self::MENSAJES);

        $matricula = $this->matricula($estudiante, $datos['anio'] ?? null);
        if (in_array($matricula->estado, ['activo', 'graduado'], true)) {
            throw ValidationException::withMessages(['razon' => 'El estudiante no está deshabilitado.']);
        }

        DB::transaction(function () use ($request, $matricula, $datos) {
            DB::table('matriculas')->where('id', $matricula->id)->update([
                'estado' => 'activo',
                'resultado' => null,
                'fecha_retiro' => null,
                'motivo_retiro' => null,
                'deshabilitado_por' => null,
                'deshabilitado_en' => null,
                'updated_at' => now(),
            ]);
            $this->anotar($request, $matricula, 'habilitada', 'activo', trim($datos['razon']), now()->toDateString());
        });

        return back()->with('success', 'Estudiante habilitado de nuevo.');
    }

    /**
     * La matrícula del estudiante en el año pedido, si es el que está en curso o el planeado;
     * sin año, la del año en curso.
     */
    private function matricula(int $estudiante, ?int $anio): object
    {
        $matricula = DB::table('matriculas as m')
            ->join('anios_lectivos as al', 'al.id', '=', 'm.anio_lectivo_id')
            ->when($anio,
                fn ($q) => $q->where('al.anio', $anio)->whereIn('al.estado', AniosLectivos::ABIERTOS),
                fn ($q) => $q->where('al.estado', 'activo'))
            ->where('m.estudiante_id', $estudiante)
            ->tap(fn ($q) => Alcance::filtrar($q, request()->user(), 'm.sede_id', 'm.grado_id'))
            ->first(['m.id', 'm.estudiante_id', 'm.estado', 'al.anio', 'al.estado as estado_anio']);

        if (! $matricula) {
            throw ValidationException::withMessages(['razon' => $anio
                ? "El estudiante no tiene matrícula en {$anio}, o ese año ya cerró."
                : 'El estudiante no tiene matrícula en el año en curso.']);
        }
        $matricula->anio = (int) $matricula->anio;

        return $matricula;
    }

    private function anotar(Request $request, object $matricula, string $tipo, string $estadoNuevo, string $razon, string $fecha): void
    {
        DB::table('novedades_matricula')->insert([
            'matricula_id' => $matricula->id,
            'tipo' => $tipo,
            'estado_anterior' => $matricula->estado,
            'estado_nuevo' => $estadoNuevo,
            'razon' => $razon,
            'fecha' => $fecha,
            'user_id' => $request->user()->id,
            'created_at' => now(),
        ]);
    }
}
