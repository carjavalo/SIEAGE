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
}
