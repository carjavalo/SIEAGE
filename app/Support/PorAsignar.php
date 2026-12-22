<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Los estudiantes activos a los que aún hay que asignarles algo en un año abierto: el grupo
 * (6.º llega sin grupo al promover; al importar también pueden quedar sin él) o, en el año
 * planeado, la técnica de media (10.º llega sin elegirla). La jornada va con el grupo.
 */
final class PorAsignar
{
    /**
     * Qué le falta a la matrícula: «grupo», «tecnica» (con el grupo ya puesto) o null. Lo usan la
     * lista de Estudiantes y el resumen, para que siempre cuenten lo mismo. Pide los alias m
     * (matriculas), al (anios_lectivos), gr (grados) y g (grupos, con left join).
     */
    public const SQL = "case
        when m.estado <> 'activo' or al.estado not in ('activo', 'planeado') then null
        when m.grupo_id is null then 'grupo'
        when al.estado = 'planeado' and gr.numero >= ".Promocion::GRADO_TECNICA." and m.modalidad_id is null
            and coalesce(m.jornada, g.jornada, '') <> '".Ciclos::JORNADA."' then 'tecnica'
        end";

    /**
     * Dónde están: por año abierto y grado, cuántos sin grupo y cuántos sin técnica. Solo los
     * grados con alguno. `$alcance` limita a lo que ve el usuario (sede elegida, sedes y grados).
     *
     * @return Collection<int, array{anio: int, grado_id: int, grado: string, sin_grupo: int, sin_tecnica: int}>
     */
    public static function resumen(callable $alcance): Collection
    {
        $faltan = DB::table('matriculas as m')
            ->join('estudiantes as e', 'e.id', '=', 'm.estudiante_id')
            ->join('anios_lectivos as al', 'al.id', '=', 'm.anio_lectivo_id')
            ->join('grados as gr', 'gr.id', '=', 'm.grado_id')
            ->leftJoin('grupos as g', 'g.id', '=', 'm.grupo_id')
            ->whereIn('al.estado', AniosLectivos::ABIERTOS)
            ->where('m.estado', 'activo')
            ->whereNull('e.deleted_at')
            ->tap($alcance)
            ->select(['al.anio', 'gr.id as grado_id', 'gr.numero', 'gr.nombre as grado', DB::raw(self::SQL.' as falta')]);

        return DB::query()->fromSub($faltan, 'f')
            ->whereNotNull('falta')
            ->groupBy('anio', 'grado_id', 'numero', 'grado')
            ->orderBy('anio')
            ->orderBy('numero')
            ->selectRaw("anio, grado_id, grado, sum(case when falta = 'grupo' then 1 else 0 end) as sin_grupo, sum(case when falta = 'tecnica' then 1 else 0 end) as sin_tecnica")
            ->get()
            ->map(fn ($f) => [
                'anio' => (int) $f->anio, 'grado_id' => (int) $f->grado_id, 'grado' => $f->grado,
                'sin_grupo' => (int) $f->sin_grupo, 'sin_tecnica' => (int) $f->sin_tecnica,
            ]);
    }
}
