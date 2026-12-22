<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use Database\Seeders\DatosInicialesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * En el año planeado (2027, después de promover) se trabaja como en el año en curso:
 * deshabilitar, cambiar de grupo, deshacer la promoción y marcar que reprobó.
 */
class AnioPlaneadoTest extends TestCase
{
    use RefreshDatabase;

    private User $secretaria;

    /** Un activo de cuarto en 2026, ya promovido a quinto en 2027. */
    private object $m;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatosInicialesSeeder::class);
        $this->secretaria = User::factory()->create(['rol_id' => Rol::where('nombre', 'secretaria')->value('id')]);

        $this->crearGruposDelSiguiente();
        $this->m = DB::table('matriculas as m')->join('grupos as g', 'g.id', '=', 'm.grupo_id')
            ->where('m.anio_lectivo_id', $this->anioId(2026))->where('m.grado_id', $this->grado(4))->where('m.estado', 'activo')
            ->orderBy('m.id')->first(['m.*']);
        $this->actingAs($this->secretaria)->post('/promociones', ['anio' => 2026, 'estudiante_id' => $this->m->estudiante_id])->assertSessionHasNoErrors();
    }

    private function grado(int $numero): int
    {
        return DB::table('grados')->where('numero', $numero)->value('id');
    }

    private function anioId(int $anio): ?int
    {
        return DB::table('anios_lectivos')->where('anio', $anio)->value('id');
    }

    /** Su matrícula de 2027 (null si no tiene). */
    private function en2027(): ?object
    {
        return DB::table('matriculas')->where('estudiante_id', $this->m->estudiante_id)->where('anio_lectivo_id', $this->anioId(2027))->first();
    }

    private function en2026(): object
    {
        return DB::table('matriculas')->where('id', $this->m->id)->first();
    }

    public function test_la_ficha_de_2027_trae_de_donde_viene_y_los_grupos_de_2027()
    {
        $this->actingAs($this->secretaria)->get("/estudiantes?anio=2027&ver={$this->m->estudiante_id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('detalle.actual.anio', 2027)
                ->where('detalle.origen.anio', 2026)
                ->where('detalle.origen.reprobado', false)
                ->where('detalle.sedes', fn ($sedes) => collect($sedes)->flatMap(fn ($s) => $s['grupos'])->isNotEmpty())
            );

        // Los grupos para cambiar a varios a la vez: los de 2027.
        $ids2027 = DB::table('grupos')->where('anio_lectivo_id', $this->anioId(2027))->pluck('id')->all();
        $grupos = collect($this->actingAs($this->secretaria)->getJson('/estudiantes/grupos-para-cambiar?anio=2027')->assertOk()->json())
            ->flatMap(fn ($s) => collect($s['grupos'])->pluck('id'));
        $this->assertNotEmpty($grupos);
        $this->assertEmpty($grupos->diff($ids2027), 'solo grupos de 2027');

        // En 2026 la ficha no trae «origen» (no viene de ninguna promoción).
        $this->actingAs($this->secretaria)->get("/estudiantes?anio=2026&ver={$this->m->estudiante_id}")
            ->assertInertia(fn (Assert $page) => $page->where('detalle.actual.anio', 2026)->where('detalle.origen', null));
    }

    public function test_se_deshabilita_y_habilita_en_2027_sin_tocar_2026()
    {
        $id = $this->m->estudiante_id;

        // «Perdió el año» no aplica a un año que no ha empezado.
        $this->actingAs($this->secretaria)
            ->post("/estudiantes/{$id}/deshabilitar", ['motivo' => 'perdio', 'razon' => 'Perdió el año.', 'fecha' => '2026-11-20', 'anio' => 2027])
            ->assertSessionHasErrors('motivo');

        $this->actingAs($this->secretaria)
            ->post("/estudiantes/{$id}/deshabilitar", ['motivo' => 'traslado', 'razon' => 'Se va a vivir a Cali.', 'fecha' => '2026-11-20', 'anio' => 2027])
            ->assertSessionHasNoErrors();

        $this->assertSame('retirado', $this->en2027()->estado);
        $this->assertSame('Trasladado: Se va a vivir a Cali.', $this->en2027()->motivo_retiro);
        $this->assertSame('activo', $this->en2026()->estado, 'en 2026 sigue activo');
        $this->assertSame('promovido', $this->en2026()->resultado);
        $this->assertDatabaseHas('novedades_matricula', ['matricula_id' => $this->en2027()->id, 'tipo' => 'deshabilitada']);

        $this->actingAs($this->secretaria)->post("/estudiantes/{$id}/habilitar", ['razon' => 'Al final se queda.', 'anio' => 2027])
            ->assertSessionHasNoErrors();
        $this->assertSame('activo', $this->en2027()->estado);

        // Un año cerrado no se toca.
        DB::table('anios_lectivos')->insertOrIgnore(['anio' => 2025, 'estado' => 'cerrado', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->secretaria)
            ->post("/estudiantes/{$id}/deshabilitar", ['motivo' => 'retiro', 'razon' => 'Se retiró.', 'fecha' => '2026-11-20', 'anio' => 2025])
            ->assertSessionHasErrors('razon');
    }

    public function test_se_cambia_de_grupo_en_2027()
    {
        $actual = $this->en2027();
        $otro = DB::table('grupos')->where('anio_lectivo_id', $this->anioId(2027))->where('grado_id', $this->grado(5))
            ->where('id', '<>', $actual->grupo_id)->value('id');
        $this->assertNotNull($otro, 'hace falta otro grupo de quinto en 2027');
        // Que haya cupo.
        DB::table('grupos')->where('id', $otro)->update(['cupos_proyectados' => 99]);

        $this->actingAs($this->secretaria)
            ->post("/estudiantes/{$this->m->estudiante_id}/cambiar-grupo", ['grupo_id' => $otro, 'razon' => 'La familia pidió la otra jornada.'])
            ->assertSessionHasNoErrors();

        $this->assertSame($otro, (int) $this->en2027()->grupo_id);
        $this->assertSame((int) $this->m->grupo_id, (int) $this->en2026()->grupo_id, 'su grupo de 2026 no cambia');
        $this->assertDatabaseHas('novedades_matricula', ['matricula_id' => $actual->id, 'tipo' => 'cambio_grupo']);

        // A varios a la vez también (aquí, de vuelta a su grupo).
        $this->actingAs($this->secretaria)
            ->post('/estudiantes/cambiar-grupo', ['estudiantes' => [$this->m->estudiante_id], 'grupo_id' => $actual->grupo_id, 'razon' => 'Vuelve a su grupo de siempre.'])
            ->assertSessionHasNoErrors();
        $this->assertSame((int) $actual->grupo_id, (int) $this->en2027()->grupo_id);
    }

    public function test_desde_2027_se_marca_que_reprobo_y_queda_repitiendo_en_2027()
    {
        $id = $this->m->estudiante_id;
        $this->assertSame($this->grado(5), (int) $this->en2027()->grado_id);

        $this->actingAs($this->secretaria)->post("/estudiantes/{$id}/reprobar", ['razon' => 'Perdió en la comisión de evaluación.', 'anio' => 2027])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($t) => str_contains($t, 'ahora repite'));

        // La marca va en 2026 y en 2027 ya repite cuarto, sin volver a promoverlo.
        $this->assertSame('reprobado', $this->en2026()->resultado);
        $this->assertSame([$this->grado(4), 'repitente'], [(int) $this->en2027()->grado_id, $this->en2027()->condicion]);
        $this->actingAs($this->secretaria)->get("/estudiantes?anio=2027&ver={$id}")
            ->assertInertia(fn (Assert $page) => $page->where('detalle.origen.reprobado', true));

        // Fue un error: se quita y en 2027 pasa a quinto otra vez.
        $this->actingAs($this->secretaria)->delete("/estudiantes/{$id}/reprobar", ['razon' => 'Aprobó la recuperación.', 'anio' => 2027])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($t) => str_contains($t, 'pasó a'));
        $this->assertSame('promovido', $this->en2026()->resultado);
        $this->assertSame([$this->grado(5), 'antiguo'], [(int) $this->en2027()->grado_id, $this->en2027()->condicion]);

        // Desde 2026 sigue como antes: se quita la de 2027 y se vuelve a promover a mano.
        $this->actingAs($this->secretaria)->post("/estudiantes/{$id}/reprobar", ['razon' => 'Se marcó tarde en la comisión.'])
            ->assertSessionHasNoErrors();
        $this->assertNull($this->en2027());
    }

    public function test_desde_2027_se_deshace_la_promocion_de_uno()
    {
        $this->actingAs($this->secretaria)->post('/promociones/revertir', ['anio' => 2027, 'estudiante_id' => $this->m->estudiante_id])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->en2027());
        $this->assertNull($this->en2026()->resultado);
        $this->assertSame('activo', $this->en2026()->estado);
    }

    public function test_los_documentos_se_guardan_en_la_matricula_que_se_ve()
    {
        $this->actingAs($this->secretaria)
            ->put("/estudiantes/{$this->m->estudiante_id}/documentos", ['documentos' => ['fotos' => 'entregado'], 'matricula_id' => $this->en2027()->id])
            ->assertSessionHasNoErrors();

        $this->assertSame(['fotos' => 'entregado'], json_decode($this->en2027()->documentos, true));
        $this->assertNotSame(['fotos' => 'entregado'], json_decode($this->en2026()->documentos ?? '[]', true));
    }

    public function test_sexto_sin_grupo_en_2027_recibe_grupo_y_su_jornada_y_deja_de_estar_por_asignar()
    {
        // Uno de quinto de Rafael Pombo pasa a sexto de Los Farallones en 2027, sin grupo ni jornada.
        $quinto = DB::table('matriculas as m')->join('sedes as s', 's.id', '=', 'm.sede_id')
            ->where('m.anio_lectivo_id', $this->anioId(2026))->where('m.grado_id', $this->grado(5))->where('m.estado', 'activo')->where('s.codigo', 'RP')
            ->first(['m.estudiante_id']);
        $this->actingAs($this->secretaria)->post('/promociones', ['anio' => 2026, 'estudiante_id' => $quinto->estudiante_id])->assertSessionHasNoErrors();
        $id = $quinto->estudiante_id;
        $this->actingAs($this->secretaria)->get("/estudiantes/{$id}?anio=2027")
            ->assertInertia(fn (Assert $page) => $page->where('actual.por_asignar.grupo', true)->where('actual.por_asignar.jornada', true));

        // Los grupos para elegir dicen su jornada.
        $lf = DB::table('sedes')->where('codigo', 'LF')->value('id');
        $grupo = DB::table('grupos')->where(['anio_lectivo_id' => $this->anioId(2027), 'sede_id' => $lf, 'grado_id' => $this->grado(6)])->orderBy('numero')->first();
        DB::table('grupos')->where('id', $grupo->id)->update(['jornada' => 'Tarde']);
        $deLaLista = collect($this->actingAs($this->secretaria)->getJson('/estudiantes/grupos-para-cambiar?anio=2027')->json())
            ->flatMap(fn ($s) => $s['grupos'])->firstWhere('id', $grupo->id);
        $this->assertSame('Tarde', $deLaLista['jornada']);

        $this->actingAs($this->secretaria)->from("/estudiantes?anio=2027&ver={$id}")
            ->post("/estudiantes/{$id}/cambiar-grupo", ['grupo_id' => $grupo->id, 'razon' => 'Se arman los grupos de sexto.'])
            ->assertSessionHasNoErrors();

        // Ya no sale «Por asignar»: ni en la ficha completa ni en la constancia ni en la lista.
        $this->actingAs($this->secretaria)->get("/estudiantes/{$id}?anio=2027")
            ->assertInertia(fn (Assert $page) => $page
                ->where('actual.grupo', $grupo->codigo)
                ->where('actual.jornada', 'Tarde')
                ->where('actual.por_asignar', ['grupo' => false, 'jornada' => false, 'tecnica' => false]));
        $constancia = $this->actingAs($this->secretaria)->get("/estudiantes/{$id}/constancia?anio=2027")->viewData('page')['props']['constancias'][0]['estudiante'];
        $this->assertSame([$grupo->codigo, 'Tarde'], [$constancia['grupo'], $constancia['jornada']]);
        $this->actingAs($this->secretaria)->get('/estudiantes?anio=2027&sede=LF&grado='.$this->grado(6))
            ->assertInertia(fn (Assert $page) => $page->where('estudiantes', fn ($lista) => collect($lista)->firstWhere('id', $id)['jornada'] === 'Tarde'));
    }

    /** Promueve a dos de noveno de 2026 (no sabatinos): en 2027 llegan a décimo sin técnica. */
    private function dosDeDecimo(): array
    {
        $ids = DB::table('matriculas as m')->leftJoin('grupos as g', 'g.id', '=', 'm.grupo_id')
            ->where('m.anio_lectivo_id', $this->anioId(2026))->where('m.grado_id', $this->grado(9))->where('m.estado', 'activo')
            ->whereRaw("coalesce(m.jornada, g.jornada) <> 'Sabatina'")
            ->orderBy('m.id')->limit(2)->pluck('m.estudiante_id')->all();
        foreach ($ids as $id) {
            $this->actingAs($this->secretaria)->post('/promociones', ['anio' => 2026, 'estudiante_id' => $id])->assertSessionHasNoErrors();
        }
        $this->assertSame(2, DB::table('matriculas')->whereIn('estudiante_id', $ids)->where('anio_lectivo_id', $this->anioId(2027))
            ->where('grado_id', $this->grado(10))->whereNull('modalidad_id')->count());

        return $ids;
    }

    public function test_decimo_de_2027_recibe_la_tecnica_a_varios_y_se_ve_en_la_lista_la_ficha_y_la_constancia()
    {
        [$a, $b] = $this->dosDeDecimo();
        $this->actingAs($this->secretaria)->get("/estudiantes/{$a}?anio=2027")
            ->assertInertia(fn (Assert $page) => $page->where('actual.modalidad', null)->where('actual.por_asignar.tecnica', true));
        $constancia = fn (int $id) => $this->actingAs($this->secretaria)->get("/estudiantes/{$id}/constancia?anio=2027")
            ->viewData('page')['props']['constancias'][0]['estudiante'];
        $this->assertSame('Por asignar', $constancia($a)['modalidad']);

        $tecnica = DB::table('modalidades')->where('activa', true)->orderBy('id')->first(['id', 'nombre']);
        $this->actingAs($this->secretaria)->from('/estudiantes?anio=2027')
            ->post('/estudiantes/modalidad', ['estudiantes' => [$a, $b], 'anio' => 2027, 'modalidad_id' => $tecnica->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Técnica {$tecnica->nombre} para 2 estudiantes en 2027.");

        $this->assertSame(2, DB::table('matriculas')->whereIn('estudiante_id', [$a, $b])->where('anio_lectivo_id', $this->anioId(2027))
            ->where('modalidad_id', $tecnica->id)->count());
        // Solo la de 2027: la de 2026 (noveno) no lleva técnica.
        $this->assertSame(0, DB::table('matriculas')->whereIn('estudiante_id', [$a, $b])->where('anio_lectivo_id', $this->anioId(2026))
            ->whereNotNull('modalidad_id')->count());
        // En el historial de cada uno, con el año.
        $anotado = json_decode(DB::table('cambios_ficha')->where('estudiante_id', $a)->where('accion', 'modalidad_editada')->value('cambios'), true);
        $this->assertSame(['modalidad' => [null, $tecnica->nombre], 'anio' => 2027], $anotado);

        // Ya no sale «Por asignar»: ficha, constancia, el bloque «Año 2027» viendo 2026 y la lista.
        $this->actingAs($this->secretaria)->get("/estudiantes/{$a}?anio=2027")
            ->assertInertia(fn (Assert $page) => $page->where('actual.modalidad', $tecnica->nombre)->where('actual.por_asignar.tecnica', false));
        $this->assertSame($tecnica->nombre, $constancia($b)['modalidad']);
        $this->actingAs($this->secretaria)->get("/estudiantes/{$a}?anio=2026")
            ->assertInertia(fn (Assert $page) => $page->where('promocion.modalidad', $tecnica->nombre));
        $this->actingAs($this->secretaria)->get('/estudiantes?anio=2027&grado='.$this->grado(10))
            ->assertInertia(fn (Assert $page) => $page
                ->where('estudiantes', fn ($lista) => collect($lista)->firstWhere('id', $a)['modalidad'] === $tecnica->nombre)
                ->where('modalidades', fn ($m) => collect($m)->pluck('id')->contains($tecnica->id)));

        // Quitarla: vuelve a quedar por asignar.
        $this->actingAs($this->secretaria)->post('/estudiantes/modalidad', ['estudiantes' => [$a], 'anio' => 2027, 'modalidad_id' => null])
            ->assertSessionHasNoErrors();
        $this->assertNull(DB::table('matriculas')->where('estudiante_id', $a)->where('anio_lectivo_id', $this->anioId(2027))->value('modalidad_id'));
    }

    public function test_los_que_estan_por_asignar_se_cuentan_por_grado_y_se_filtran_en_la_lista()
    {
        // Uno de sexto sin grupo y dos de décimo sin técnica, en 2027.
        $sexto = DB::table('matriculas')->where('anio_lectivo_id', $this->anioId(2026))->where('grado_id', $this->grado(5))->where('estado', 'activo')->value('estudiante_id');
        $this->actingAs($this->secretaria)->post('/promociones', ['anio' => 2026, 'estudiante_id' => $sexto])->assertSessionHasNoErrors();
        [$a, $b] = $this->dosDeDecimo();
        $en2027 = fn (int $id) => DB::table('matriculas')->where('estudiante_id', $id)->where('anio_lectivo_id', $this->anioId(2027));
        $resumen = fn (string $url = '/estudiantes?anio=2026', ?User $quien = null) => $this->actingAs($quien ?? $this->secretaria)->get($url)->viewData('page')['props']['porAsignar'];
        $falta = fn (int $id, int $grado) => collect($this->actingAs($this->secretaria)->get('/estudiantes?anio=2027&grado='.$this->grado($grado))
            ->viewData('page')['props']['estudiantes'])->firstWhere('id', $id)->por_asignar;

        // Se avisa aunque se esté viendo 2026: en qué año y grado están y qué les falta.
        $this->assertSame([
            [2027, $this->grado(6), 1, 0],
            [2027, $this->grado(10), 0, 2],
        ], array_map(fn ($g) => [$g['anio'], $g['grado_id'], $g['sin_grupo'], $g['sin_tecnica']], $resumen()));
        $this->assertSame(['grupo', 'tecnica', 'tecnica'], [$falta($sexto, 6), $falta($a, 10), $falta($b, 10)]);

        // El enlace abre la lista ya filtrada; sin él, no.
        $this->actingAs($this->secretaria)->get('/estudiantes?anio=2027&grado='.$this->grado(6).'&por_asignar=1')
            ->assertInertia(fn (Assert $page) => $page->where('gradoId', $this->grado(6))->where('soloPorAsignar', true));
        $this->actingAs($this->secretaria)->get('/estudiantes?anio=2027')->assertInertia(fn (Assert $page) => $page->where('soloPorAsignar', false));

        // Con una sede elegida, solo los de esa sede.
        $codigo = fn (int $id) => DB::table('sedes')->where('id', $en2027($id)->value('sede_id'))->value('codigo');
        $otra = DB::table('sedes')->whereNotIn('codigo', [$codigo($sexto), $codigo($a), $codigo($b)])->value('codigo');
        $this->assertSame([], $resumen("/estudiantes?anio=2027&sede={$otra}"));

        // Al asignar, el retirado y el sabatino (no lleva técnica) dejan de contar.
        $en2027($sexto)->update(['grupo_id' => DB::table('grupos')->where('anio_lectivo_id', $this->anioId(2027))->where('grado_id', $this->grado(6))->value('id')]);
        $en2027($a)->update(['estado' => 'retirado']);
        $en2027($b)->update(['jornada' => 'Sabatina']);
        $this->assertSame([], $resumen());
        $this->assertSame([null, null, null], [$falta($sexto, 6), $falta($a, 10), $falta($b, 10)]);

        // En el año en curso, a quien quedó sin grupo también; en uno cerrado, no. La técnica solo en el planeado.
        DB::table('matriculas')->where('id', $this->m->id)->update(['grupo_id' => null]);
        $this->assertSame([[2026, $this->grado(4), 1, 0]], array_map(fn ($g) => [$g['anio'], $g['grado_id'], $g['sin_grupo'], $g['sin_tecnica']], $resumen()));
        // El docente no asigna: a él no se le avisa.
        $docente = User::factory()->create(['rol_id' => Rol::where('nombre', 'docente')->value('id')]);
        $this->assertSame([], $resumen('/estudiantes?anio=2026', $docente));
        DB::table('anios_lectivos')->where('anio', 2026)->update(['estado' => 'cerrado']);
        $this->assertSame([], $resumen());
    }

    public function test_la_tecnica_a_varios_es_todo_o_nada_y_solo_de_decimo_y_once_no_sabatinos()
    {
        [$a, $b] = $this->dosDeDecimo();
        $tecnica = (int) DB::table('modalidades')->where('activa', true)->value('id');
        $sinTecnica = fn () => DB::table('matriculas')->whereIn('estudiante_id', [$a, $b, $this->m->estudiante_id])
            ->where('anio_lectivo_id', $this->anioId(2027))->whereNull('modalidad_id')->count();
        $asignar = fn (array $datos) => $this->actingAs($this->secretaria)->from('/estudiantes?anio=2027')
            ->post('/estudiantes/modalidad', ['estudiantes' => [$a, $b], 'anio' => 2027, 'modalidad_id' => $tecnica, ...$datos]);

        // Con uno de quinto entre los marcados: no se cambia a nadie.
        $asignar(['estudiantes' => [$a, $b, $this->m->estudiante_id]])->assertSessionHasErrors('estudiantes');
        // Un ciclo sabatino tampoco lleva técnica.
        DB::table('matriculas')->where('estudiante_id', $b)->where('anio_lectivo_id', $this->anioId(2027))->update(['jornada' => 'Sabatina']);
        $asignar([])->assertSessionHasErrors('estudiantes');
        DB::table('matriculas')->where('estudiante_id', $b)->where('anio_lectivo_id', $this->anioId(2027))->update(['jornada' => 'Mañana']);
        // Una técnica que ya no se ofrece, un año cerrado o que no existe: no.
        $vieja = DB::table('modalidades')->insertGetId(['nombre' => 'Técnica que se cerró', 'activa' => false]);
        $asignar(['modalidad_id' => $vieja])->assertSessionHasErrors('modalidad_id');
        $this->actingAs($this->secretaria)->put("/estudiantes/{$a}/modalidad", [
            'matricula_id' => DB::table('matriculas')->where('estudiante_id', $a)->where('anio_lectivo_id', $this->anioId(2027))->value('id'),
            'modalidad_id' => $vieja,
        ])->assertSessionHasErrors('modalidad_id');
        $asignar(['anio' => 2001])->assertSessionHasErrors('anio');
        $this->assertSame(3, $sinTecnica(), 'no se cambió a nadie');

        // Sin el permiso de editar estudiantes: prohibido.
        $docente = User::factory()->create(['rol_id' => Rol::where('nombre', 'docente')->value('id')]);
        $this->actingAs($docente)->post('/estudiantes/modalidad', ['estudiantes' => [$a], 'anio' => 2027, 'modalidad_id' => $tecnica])->assertForbidden();
        $this->assertSame(3, $sinTecnica());
    }
}
