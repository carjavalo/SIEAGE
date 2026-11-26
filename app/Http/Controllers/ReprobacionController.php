<?php

namespace App\Http\Controllers;

use App\Support\Alcance;
use App\Support\Promocion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Marcar que un estudiante reprobó el año: sigue activo, pero al promover repite
 * su mismo grado en el año siguiente (y queda como repitente), en vez de pasar
 * al siguiente. Se puede quitar si fue un error. Queda en el historial de la
 * matrícula con la razón y quién lo hizo.
 *
 * Si ya lo habían promovido, esa matrícula del año siguiente se quita para que,
 * al promover otra vez, quede en el grado correcto.
 *
 * Desde el año planeado (?anio=2027, mirando a quien llegó por la promoción) se marca
 * o se quita en su matrícula del año en curso (2026) y, como ya estaba promovido, se
 * vuelve a promover enseguida: queda repitiendo su grado (o en el siguiente) en 2027
 * sin tener que volver a 2026 a promoverlo.
 */
class ReprobacionController extends Controller
{
    public function reprobar(Request $request, int $estudiante): RedirectResponse
    {
        [$razon, $anio] = $this->datos($request);
        $m = $this->matriculaEnCurso($estudiante, $anio);
        if ($m->estado !== 'activo') {
            throw ValidationException::withMessages(['razon' => 'Solo se marca la reprobación de un estudiante activo.']);
        }
        if ($m->resultado === 'reprobado') {
            throw ValidationException::withMessages(['razon' => 'Ya está marcado: repetirá el grado.']);
        }

        [$quitada, $ahora] = DB::transaction(function () use ($request, $m, $razon, $anio) {
            DB::table('matriculas')->where('id', $m->id)->update(['resultado' => 'reprobado', 'updated_at' => now()]);
            $this->anotar($request, $m, 'reprobada', $razon);

            $quitada = $this->quitarPromocion($m);

            return [$quitada, $this->promoverOtraVez($request, $m, $anio, $quitada)];
        });

        if ($ahora) {
            return back()->with('success', "Reprobó {$m->grado} en {$m->anio}: ahora repite {$ahora}.");
        }

        return back()->with('success', "Reprobó {$m->grado}: al promover, repetirá {$m->grado} en ".($m->anio + 1).'.'
            .($quitada ? " Se quitó la matrícula de {$quitada} que ya tenía." : ''));
    }

    public function quitar(Request $request, int $estudiante): RedirectResponse
    {
        [$razon, $anio] = $this->datos($request);
        $m = $this->matriculaEnCurso($estudiante, $anio);
        if ($m->resultado !== 'reprobado') {
            throw ValidationException::withMessages(['razon' => 'No está marcado como reprobado.']);
        }

        [$quitada, $ahora] = DB::transaction(function () use ($request, $m, $razon, $anio) {
            DB::table('matriculas')->where('id', $m->id)->update(['resultado' => null, 'updated_at' => now()]);
            $this->anotar($request, $m, 'reprobacion_quitada', $razon);

            $quitada = $this->quitarPromocion($m);

            return [$quitada, $this->promoverOtraVez($request, $m, $anio, $quitada)];
        });

        if ($ahora) {
            return back()->with('success', "Ya no repite: pasó a {$ahora}.");
        }

        return back()->with('success', 'Ya no repite: al promover pasará al grado siguiente.'
            .($quitada ? " Se quitó la matrícula de {$quitada} en que repetía." : ''));
    }

    /** @return array{0: string, 1: ?int} la razón y el año que se está viendo (si llegó) */
    private function datos(Request $request): array
    {
        $datos = $request->validate([
            'razon' => ['required', 'string', 'min:5', 'max:500'],
            'anio' => ['nullable', 'integer'],
        ], self::MENSAJES);

        return [trim($datos['razon']), isset($datos['anio']) ? (int) $datos['anio'] : null];
    }

    /**
     * Pedido desde el año planeado y ya estaba promovido: se promueve de nuevo, ahora con la
     * marca puesta (o quitada). Devuelve a dónde quedó («4-2 (Purificación) en 2027»), o null si no tocaba.
     */
    private function promoverOtraVez(Request $request, object $m, ?int $anio, ?int $quitada): ?string
    {
        if ($anio !== $m->anio + 1 || $quitada === null) {
            return null;
        }
        $r = Promocion::ejecutar($m->anio, null, (int) $m->estudiante_id, Alcance::sedes($request->user()));
        if ($r['graduados'] > 0) {
            return "graduado de {$m->grado}";
        }
        $g = $r['reparto'][0] ?? null;

        return $g ? "{$g['grupo']} ({$g['sede']}) en {$r['anio']}" : null;
    }

    private const MENSAJES = [
        'razon.required' => 'Escribe la razón.',
        'razon.min' => 'Cuéntalo con un poco más de detalle (mínimo :min caracteres).',
        'razon.max' => 'Máximo :max caracteres.',
    ];

    /**
     * La matrícula del estudiante en el año lectivo en curso (de las sedes y grados del usuario).
     * `$anio` es el año que se está viendo: el que está en curso o el planeado que le sigue (desde
     * ahí también se marca, en la del año en curso); otro año no.
     */
    private function matriculaEnCurso(int $estudiante, ?int $anio = null): object
    {
        Alcance::exigirEstudiante(request()->user(), $estudiante);
        $enCurso = DB::table('anios_lectivos')->where('estado', 'activo')->value('anio');
        if ($anio !== null && $enCurso !== null && ! in_array($anio, [(int) $enCurso, (int) $enCurso + 1], true)) {
            throw ValidationException::withMessages(['razon' => "La reprobación se marca en {$enCurso} (o desde ".((int) $enCurso + 1).').']);
        }
        $m = DB::table('matriculas as m')
            ->join('anios_lectivos as al', 'al.id', '=', 'm.anio_lectivo_id')
            ->join('grados as gr', 'gr.id', '=', 'm.grado_id')
            ->where('al.estado', 'activo')
            ->where('m.estudiante_id', $estudiante)
            ->tap(fn ($q) => Alcance::filtrar($q, request()->user(), 'm.sede_id', 'm.grado_id'))
            ->first(['m.id', 'm.estudiante_id', 'm.estado', 'm.resultado', 'al.anio', 'gr.nombre as grado']);

        if (! $m) {
            throw ValidationException::withMessages(['razon' => 'El estudiante no tiene matrícula en el año en curso.']);
        }
        $m->anio = (int) $m->anio;

        return $m;
    }

    /** Si ya tenía matrícula en el año siguiente (planeado), se quita; devuelve ese año. */
    private function quitarPromocion(object $m): ?int
    {
        $planeada = DB::table('matriculas as sig')
            ->join('anios_lectivos as al', 'al.id', '=', 'sig.anio_lectivo_id')
            ->where('sig.estudiante_id', $m->estudiante_id)
            ->where('al.estado', 'planeado')
            ->first(['sig.id', 'al.anio']);
        if (! $planeada) {
            return null;
        }
        DB::table('matriculas')->where('id', $planeada->id)->delete();

        return (int) $planeada->anio;
    }

    private function anotar(Request $request, object $m, string $tipo, string $razon): void
    {
        DB::table('novedades_matricula')->insert([
            'matricula_id' => $m->id,
            'tipo' => $tipo,
            'estado_anterior' => $m->estado,
            'estado_nuevo' => $m->estado,
            'razon' => $razon,
            'fecha' => now()->toDateString(),
            'user_id' => $request->user()->id,
            'created_at' => now(),
        ]);
    }
}
