<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatosInicialesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Constancias de matrícula para imprimir: la de un estudiante y las de un grupo, grado, sede o todo el colegio. */
class ConstanciasTest extends TestCase
{
    use RefreshDatabase;

    private function anioActivo(): object
    {
        return DB::table('anios_lectivos')->where('estado', 'activo')->first();
    }

    public function test_sin_sesion_no_se_ven()
    {
        $this->get('/constancias')->assertRedirect('/login');
        $this->get('/estudiantes/1/constancia')->assertRedirect('/login');
    }

    public function test_la_de_un_estudiante_trae_su_matricula_acudiente_e_historia()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        // Un estudiante activo este año que ya estudiaba aquí antes.
        $id = DB::table('matriculas as m')
            ->where('m.anio_lectivo_id', $anio->id)
            ->whereExists(fn ($q) => $q->from('matriculas as h')->whereColumn('h.estudiante_id', 'm.estudiante_id')->where('h.anio_lectivo_id', '<>', $anio->id))
            ->whereExists(fn ($q) => $q->from('estudiante_acudiente as ea')->whereColumn('ea.estudiante_id', 'm.estudiante_id'))
            ->value('m.estudiante_id');
        $anios = DB::table('matriculas as m')->join('anios_lectivos as al', 'al.id', '=', 'm.anio_lectivo_id')->where('m.estudiante_id', $id)->orderBy('al.anio')->pluck('al.anio')->all();

        $this->actingAs(User::first())
            ->get("/estudiantes/{$id}/constancia")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('constancias/index')
                ->has('constancias', 1)
                ->where('constancias.0.anio', $anio->anio)
                ->where('constancias.0.historia', fn ($h) => collect($h)->pluck('anio')->all() === $anios)
                ->whereNot('constancias.0.acudiente', null)
                ->has('constancias.0.acudiente.telefonos')
                ->where('institucion.nit', DB::table('instituciones')->value('nit'))
                ->where('volver', "/estudiantes/{$id}"));
    }

    public function test_la_de_un_año_anterior_solo_cuenta_hasta_ese_año()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $id = DB::table('matriculas as m')
            ->join('anios_lectivos as al', 'al.id', '=', 'm.anio_lectivo_id')
            ->where('al.anio', $anio->anio - 1)
            ->whereExists(fn ($q) => $q->from('matriculas as h')->whereColumn('h.estudiante_id', 'm.estudiante_id')->where('h.anio_lectivo_id', $anio->id))
            ->value('m.estudiante_id');

        $this->actingAs(User::first())
            ->get("/estudiantes/{$id}/constancia?anio=".($anio->anio - 1))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('constancias.0.anio', $anio->anio - 1)
                ->where('constancias.0.historia', fn ($h) => collect($h)->max('anio') === $anio->anio - 1));

        $this->actingAs(User::first())->get("/estudiantes/{$id}/constancia?anio=1990")->assertNotFound();
    }

    public function test_el_año_planeado_no_cuenta_todavia()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $matricula = DB::table('matriculas')->where('anio_lectivo_id', $anio->id)->where('estado', 'activo')->first();

        // Ya promovido: tiene matrícula en el año siguiente, que todavía está planeado.
        $planeado = DB::table('anios_lectivos')->insertGetId(['anio' => $anio->anio + 1, 'estado' => 'planeado']);
        $siguiente = (array) $matricula;
        unset($siguiente['id']);
        DB::table('matriculas')->insert([...$siguiente, 'anio_lectivo_id' => $planeado, 'grupo_id' => null]);

        $this->actingAs(User::first())
            ->get("/estudiantes/{$matricula->estudiante_id}/constancia")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('constancias.0.anio', $anio->anio)
                ->where('constancias.0.historia', fn ($h) => collect($h)->max('anio') === $anio->anio));

        // Pedida por año, sale la ficha de matrícula del año planeado (sin grupo todavía).
        $this->actingAs(User::first())
            ->get("/estudiantes/{$matricula->estudiante_id}/constancia?anio=".($anio->anio + 1))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('constancias.0.anio', $anio->anio + 1)
                ->where('constancias.0.estudiante.grupo', null));
    }

    public function test_lleva_el_correo_del_acudiente_o_si_no_tiene_el_de_la_familia()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $matricula = DB::table('matriculas as m')->where('m.anio_lectivo_id', $anio->id)->where('m.estado', 'activo')
            ->whereExists(fn ($q) => $q->from('estudiante_acudiente as ea')->whereColumn('ea.estudiante_id', 'm.estudiante_id'))
            ->first(['m.id', 'm.estudiante_id']);
        $acudientes = DB::table('estudiante_acudiente')->where('estudiante_id', $matricula->estudiante_id)->pluck('acudiente_id');
        DB::table('acudientes')->whereIn('id', $acudientes)->update(['email' => 'acudiente@correo.com']);
        DB::table('estudiantes')->where('id', $matricula->estudiante_id)->update(['correo' => 'familia@correo.com']);
        $correo = fn () => $this->actingAs(User::first())->get("/estudiantes/{$matricula->estudiante_id}/constancia")
            ->viewData('page')['props']['constancias'][0]['acudiente']['correo'];

        $this->assertSame('acudiente@correo.com', $correo());

        DB::table('acudientes')->whereIn('id', $acudientes)->update(['email' => null]);
        $this->assertSame('familia@correo.com', $correo());

        // Sin ninguno de los dos: el que dio la familia al inscribirse.
        DB::table('estudiantes')->where('id', $matricula->estudiante_id)->update(['correo' => null]);
        $documento = DB::table('estudiantes')->where('id', $matricula->estudiante_id)->value('numero_documento');
        DB::table('solicitudes_inscripcion')->insert(['numero_documento' => $documento, 'acudiente_correo' => 'inscripcion@correo.com', 'correo' => 'otro@correo.com',
            'primer_nombre' => 'A', 'primer_apellido' => 'B', 'sexo' => 'F', 'pais_nacimiento' => 'Colombia', 'ciudad_nacimiento' => 'Cali', 'fecha_nacimiento' => '2014-01-01',
            'tipo_documento' => 'T.I.', 'ciudad_expedicion' => 'Cali', 'grado_id' => DB::table('grados')->value('id'), 'tipo_sangre' => 'O+', 'sisben' => '1', 'eps' => 'X',
            'grupo_etnico' => 'Mestizo', 'direccion' => 'C', 'barrio' => 'B', 'telefono_1' => '3000000000', 'telefono_2' => '3000000000',
            'acudiente_primer_nombre' => 'C', 'acudiente_primer_apellido' => 'D', 'acudiente_numero_documento' => '99999', 'acudiente_ciudad_expedicion' => 'Cali', 'acudiente_fecha_nacimiento' => '1980-01-01', 'autorizo_datos_en' => now(),
            'acudiente_parentesco_id' => DB::table('parentescos')->value('id'), 'acudiente_telefono_1' => '3000000000', 'acudiente_telefono_2' => '3000000000',
            'estado' => 'aprobada', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('inscripcion@correo.com', $correo());
    }

    public function test_en_el_anio_planeado_por_asignar_sale_solo_si_aun_falta()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $planeado = DB::table('anios_lectivos')->insertGetId(['anio' => $anio->anio + 1, 'estado' => 'planeado']);
        $grado = fn (int $numero) => DB::table('grados')->where('numero', $numero)->value('id');
        // La constancia del año planeado de un activo del grado anterior (el n-ésimo), ya en $numero con $datos.
        $constancia = function (int $numero, int $cual, array $datos) use ($anio, $planeado, $grado) {
            $m = (array) DB::table('matriculas')->where('anio_lectivo_id', $anio->id)->where('estado', 'activo')
                ->where('grado_id', $grado($numero - 1))->orderBy('id')->skip($cual)->first();
            $estudiante = $m['estudiante_id'];
            unset($m['id']);
            DB::table('matriculas')->insert([...$m, 'anio_lectivo_id' => $planeado, 'grado_id' => $grado($numero), 'grupo_id' => null,
                'jornada' => null, 'modalidad_id' => null, ...$datos]);

            return $this->actingAs(User::first())->get("/estudiantes/{$estudiante}/constancia?anio=".($anio->anio + 1))
                ->viewData('page')['props']['constancias'][0]['estudiante'];
        };

        // 6.º recién promovido (sin grupo ni jornada): «Por asignar».
        $sexto = $constancia(6, 0, []);
        $this->assertSame(['Por asignar', 'Por asignar'], [$sexto['grupo'], $sexto['jornada']]);

        // Ya pasado a un grupo de sexto del año planeado: su grupo y la jornada del grupo.
        $sede = DB::table('sedes')->where('codigo', 'LF')->value('id');
        $grupo = DB::table('grupos')->insertGetId(['anio_lectivo_id' => $planeado, 'sede_id' => $sede, 'grado_id' => $grado(6), 'numero' => 9,
            'codigo' => '6-9', 'jornada' => 'Tarde', 'cupos_proyectados' => 35]);
        $conGrupo = $constancia(6, 1, ['grupo_id' => $grupo, 'sede_id' => $sede]);
        $this->assertSame(['6-9', 'Tarde'], [$conGrupo['grupo'], $conGrupo['jornada']]);

        // 10.º: sin técnica, «Por asignar»; con la técnica ya asignada, su nombre. La jornada va siempre.
        $decimo = $constancia(10, 0, ['jornada' => 'Mañana']);
        $this->assertSame(['Por asignar', 'Mañana'], [$decimo['modalidad'], $decimo['jornada']]);
        $tecnica = DB::table('modalidades')->first(['id', 'nombre']);
        $this->assertSame($tecnica->nombre, $constancia(10, 1, ['jornada' => 'Mañana', 'modalidad_id' => $tecnica->id])['modalidad']);
        // El Ciclo V (sabatino) no lleva técnica: no queda «por asignar».
        $this->assertNull($constancia(10, 2, ['jornada' => 'Sabatina'])['modalidad']);

        // En el año en curso, todo como está.
        $m = DB::table('matriculas')->where('anio_lectivo_id', $anio->id)->where('estado', 'activo')
            ->where('grado_id', $grado(6))->whereNotNull('grupo_id')->first();
        $actual = $this->actingAs(User::first())->get("/estudiantes/{$m->estudiante_id}/constancia")->viewData('page')['props']['constancias'][0]['estudiante'];
        $this->assertNotSame('Por asignar', $actual['grupo']);
    }

    public function test_la_fecha_es_la_de_matricula_y_si_falta_la_de_hoy()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $matricula = DB::table('matriculas')->where('anio_lectivo_id', $anio->id)->where('estado', 'activo')->first();
        DB::table('matriculas')->where('id', $matricula->id)->update(['fecha_matricula' => "{$anio->anio}-02-03"]);

        $this->actingAs(User::first())
            ->get("/estudiantes/{$matricula->estudiante_id}/constancia")
            ->assertInertia(fn (Assert $page) => $page->where('constancias.0.fecha', "{$anio->anio}-02-03"));

        DB::table('matriculas')->where('id', $matricula->id)->update(['fecha_matricula' => null]);
        $this->actingAs(User::first())
            ->get("/estudiantes/{$matricula->estudiante_id}/constancia")
            ->assertInertia(fn (Assert $page) => $page->where('constancias.0.fecha', now()->toDateString()));
    }

    public function test_las_de_un_grupo_son_sus_activos_en_orden_alfabetico()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $grupo = DB::table('grupos')->where('anio_lectivo_id', $anio->id)->first();
        // Uno retirado no lleva constancia.
        $retirado = DB::table('matriculas')->where('grupo_id', $grupo->id)->where('estado', 'activo')->value('id');
        DB::table('matriculas')->where('id', $retirado)->update(['estado' => 'retirado']);

        $nombres = DB::table('matriculas as m')->join('estudiantes as e', 'e.id', '=', 'm.estudiante_id')
            ->where('m.grupo_id', $grupo->id)->where('m.estado', 'activo')->orderBy('e.nombre_completo')->pluck('e.nombre_completo')->all();

        $this->actingAs(User::first())
            ->get("/constancias?anio={$anio->anio}&grupo={$grupo->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('constancias/index')
                ->where('titulo', fn ($t) => str_starts_with($t, "Grupo {$grupo->codigo}"))
                ->where('constancias', fn ($c) => collect($c)->pluck('estudiante.nombre')->all() === $nombres
                    && collect($c)->every(fn ($x) => $x['estudiante']['grupo'] === $grupo->codigo)));
    }

    public function test_por_grado_por_sede_y_todo_el_colegio()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $activos = fn ($q) => $q->where('anio_lectivo_id', $anio->id)->where('estado', 'activo');
        $sede = DB::table('sedes')->where('es_principal', true)->first();
        $grado = DB::table('matriculas')->tap($activos)->where('sede_id', $sede->id)->value('grado_id');

        $contar = fn (string $url) => count($this->actingAs(User::first())->get($url)->assertOk()->viewData('page')['props']['constancias']);

        $this->assertSame(DB::table('matriculas')->tap($activos)->where('grado_id', $grado)->count(), $contar("/constancias?anio={$anio->anio}&grado={$grado}"));
        $this->assertSame(
            DB::table('matriculas')->tap($activos)->where('grado_id', $grado)->where('sede_id', $sede->id)->count(),
            $contar("/constancias?anio={$anio->anio}&grado={$grado}&sede={$sede->codigo}"),
        );
        $this->assertSame(DB::table('matriculas')->tap($activos)->where('sede_id', $sede->id)->count(), $contar("/constancias?anio={$anio->anio}&sede={$sede->codigo}"));
        $this->assertSame(DB::table('matriculas')->tap($activos)->count(), $contar("/constancias?anio={$anio->anio}"));
    }

    public function test_un_filtro_que_no_existe_es_404()
    {
        $this->seed(DatosInicialesSeeder::class);

        $this->actingAs(User::first())->get('/constancias?grupo=999999')->assertNotFound();
        $this->actingAs(User::first())->get('/constancias?sede=NOEXISTE')->assertNotFound();
    }

    public function test_la_ficha_completa_del_anio_planeado_sigue_las_mismas_reglas_y_muestra_el_correo_de_la_inscripcion()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $planeado = DB::table('anios_lectivos')->insertGetId(['anio' => $anio->anio + 1, 'estado' => 'planeado']);
        $m = (array) DB::table('matriculas')->where('anio_lectivo_id', $anio->id)->where('estado', 'activo')
            ->where('grado_id', DB::table('grados')->where('numero', 5)->value('id'))->first();
        $estudiante = $m['estudiante_id'];
        unset($m['id']);
        // Recién promovido a sexto: sin grupo ni jornada.
        DB::table('matriculas')->insert([...$m, 'anio_lectivo_id' => $planeado, 'grado_id' => DB::table('grados')->where('numero', 6)->value('id'),
            'grupo_id' => null, 'jornada' => null]);
        DB::table('estudiantes')->where('id', $estudiante)->update(['correo' => null]);

        // Grupo y jornada van sin valor (null) y la ficha dice qué falta: así ningún campo editable recibe el texto.
        $this->actingAs(User::first())->get("/estudiantes/{$estudiante}?anio=".($anio->anio + 1))
            ->assertInertia(fn (Assert $page) => $page
                ->where('actual.anio', $anio->anio + 1)
                ->where('actual.grupo', null)
                ->where('actual.jornada', null)
                ->where('actual.por_asignar', ['grupo' => true, 'jornada' => true, 'tecnica' => false]));

        // Ya con la jornada puesta, esa deja de faltar.
        DB::table('matriculas')->where('estudiante_id', $estudiante)->where('anio_lectivo_id', $planeado)->update(['jornada' => 'Mañana']);
        $this->actingAs(User::first())->get("/estudiantes/{$estudiante}?anio=".($anio->anio + 1))
            ->assertInertia(fn (Assert $page) => $page
                ->where('actual.jornada', 'Mañana')
                ->where('actual.por_asignar', ['grupo' => true, 'jornada' => false, 'tecnica' => false]));
    }

    public function test_las_fichas_de_un_grupo_van_del_001_al_total_de_activos_en_orden_alfabetico()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anio = $this->anioActivo();
        $grupo = DB::table('matriculas')->where('anio_lectivo_id', $anio->id)->where('estado', 'activo')->whereNotNull('grupo_id')->value('grupo_id');
        $activos = DB::table('matriculas as m')->join('estudiantes as e', 'e.id', '=', 'm.estudiante_id')
            ->where('m.grupo_id', $grupo)->where('m.estado', 'activo')->whereNull('e.deleted_at')
            ->orderBy('e.nombre_completo')->orderBy('m.id')->pluck('m.estudiante_id');
        $fichas = fn () => collect($this->actingAs(User::first())->get("/constancias?anio={$anio->anio}&grupo={$grupo}")
            ->viewData('page')['props']['constancias']);

        // Una por activo, numeradas 1, 2, … hasta el total, en el orden de la lista.
        $lote = $fichas();
        $this->assertSame(range(1, $activos->count()), $lote->pluck('consecutivo')->all());
        $this->assertSame([$activos->count()], $lote->pluck('deTotal')->unique()->values()->all());

        // La ficha suelta de un estudiante lleva el mismo número que en el grupo.
        $tercero = $activos[2];
        $sola = $this->actingAs(User::first())->get("/estudiantes/{$tercero}/constancia")->viewData('page')['props']['constancias'][0];
        $this->assertSame([3, $activos->count()], [$sola['consecutivo'], $sola['deTotal']]);

        // Si uno se retira, los números se corren y el último sigue siendo el total real.
        DB::table('matriculas')->where('grupo_id', $grupo)->where('estudiante_id', $activos[0])->update(['estado' => 'retirado']);
        $lote = $fichas();
        $this->assertSame(range(1, $activos->count() - 1), $lote->pluck('consecutivo')->all());
        $retirado = $this->actingAs(User::first())->get("/estudiantes/{$activos[0]}/constancia")->viewData('page')['props']['constancias'][0];
        $this->assertNull($retirado['consecutivo'], 'quien no está activo no lleva n.º');
    }
}
