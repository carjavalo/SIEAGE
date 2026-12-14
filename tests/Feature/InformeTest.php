<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use App\Support\Documentos;
use Database\Seeders\DatosInicialesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class InformeTest extends TestCase
{
    use RefreshDatabase;

    public function test_solo_con_sesion()
    {
        $this->get('/informes/matricula')->assertRedirect('/login');
        $this->get('/informes/documentos')->assertRedirect('/login');
    }

    public function test_el_informe_cuadra_con_la_base()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anioId = DB::table('anios_lectivos')->where('anio', 2026)->value('id');
        $matriculas = DB::table('matriculas')->where('anio_lectivo_id', $anioId);
        $activos = (clone $matriculas)->where('estado', 'activo')->count();

        $this->actingAs(User::first())
            ->get('/informes/matricula?anio=2026')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('informes/matricula')
                ->where('anio', 2026)
                ->where('totales.matriculas', (clone $matriculas)->count())
                ->where('totales.activos', $activos)
                ->where('totales.nuevos', (clone $matriculas)->where('estado', 'activo')->where('condicion', 'nuevo')->count())
                ->where('totales.retirados', (clone $matriculas)->where('estado', 'retirado')->count())
                ->where('totales.grupos', DB::table('grupos')->where('anio_lectivo_id', $anioId)->count())
                ->where('totales.cupos', (int) DB::table('grupos')->where('anio_lectivo_id', $anioId)->sum('cupos_proyectados'))
                // Doce grados, de Transición (edad esperada 5) a Undécimo (16).
                ->has('grados', 12)
                ->where('grados.0.edadEsperada', 5)
                ->where('grados.11.edadEsperada', 16)
                ->has('anexo')
                ->has('sinRegistrar'));
    }

    public function test_el_anexo_trae_a_todos_los_activos_una_vez()
    {
        $this->seed(DatosInicialesSeeder::class);

        $respuesta = $this->actingAs(User::first())->get('/informes/matricula?anio=2026');
        $props = $respuesta->viewData('page')['props'];
        $enAnexo = collect($props['anexo'])->sum(fn ($g) => count($g['estudiantes']));

        // Cada grupo del anexo existe en la lista de grupos, y entre todos suman los activos con grupo.
        $ids = collect($props['grupos'])->pluck('id');
        $this->assertTrue(collect($props['anexo'])->every(fn ($g) => $ids->contains($g['grupo'])));
        $this->assertSame(collect($props['grupos'])->sum('activos'), $enAnexo);
        $this->assertLessThanOrEqual($props['totales']['activos'], $enAnexo);
    }

    public function test_filtra_por_sede_y_por_grado()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anioId = DB::table('anios_lectivos')->where('anio', 2026)->value('id');
        $lf = DB::table('sedes')->where('codigo', 'LF')->first();
        $septimo = DB::table('grados')->where('numero', 7)->value('id');
        $activos = fn (?int $sede, ?int $grado) => DB::table('matriculas')->where('anio_lectivo_id', $anioId)->where('estado', 'activo')
            ->when($sede, fn ($q) => $q->where('sede_id', $sede))->when($grado, fn ($q) => $q->where('grado_id', $grado))->count();

        $this->actingAs(User::first())->get('/informes/matricula?anio=2026&sede=LF')
            ->assertInertia(fn (Assert $page) => $page
                ->where('filtro.sede', 'LF')
                ->where('filtro.sedeNombre', $lf->nombre)
                ->where('totales.activos', $activos($lf->id, null))
                ->where('grupos', fn ($g) => collect($g)->every(fn ($x) => $x['sede_codigo'] === 'LF'))
                // El selector de grado: cada sede con los grados que tiene grupos ese año.
                ->where('opciones', fn ($o) => collect(collect($o)->firstWhere('codigo', 'LF')['grados'])->pluck('id')->map(fn ($i) => (int) $i)->sort()->values()->all()
                    === DB::table('grupos')->where('anio_lectivo_id', $anioId)->where('sede_id', $lf->id)->distinct()->orderBy('grado_id')->pluck('grado_id')->map(fn ($i) => (int) $i)->all()));

        $this->actingAs(User::first())->get("/informes/matricula?anio=2026&sede=LF&grado={$septimo}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('filtro.grado', $septimo)
                ->where('totales.activos', $activos($lf->id, $septimo))
                ->has('grados', 1)
                ->where('grupos', fn ($g) => collect($g)->every(fn ($x) => $x['sede_codigo'] === 'LF' && $x['grado'] === 7)));

        // Solo el grado, en todas las sedes.
        $this->actingAs(User::first())->get("/informes/matricula?anio=2026&grado={$septimo}")
            ->assertInertia(fn (Assert $page) => $page->where('filtro.sede', null)->where('totales.activos', $activos(null, $septimo)));

        $this->actingAs(User::first())->get('/informes/matricula?anio=2026&sede=XX')->assertNotFound();
        $this->actingAs(User::first())->get('/informes/matricula?anio=2026&grado=999')->assertNotFound();
    }

    public function test_filtra_por_grupo()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anioId = DB::table('anios_lectivos')->where('anio', 2026)->value('id');
        $grupo = DB::table('grupos as g')->join('sedes as s', 's.id', '=', 'g.sede_id')
            ->where('g.anio_lectivo_id', $anioId)->orderBy('g.id')->first(['g.id', 'g.codigo', 'g.grado_id', 's.codigo as sede']);
        $activos = DB::table('matriculas')->where('grupo_id', $grupo->id)->where('estado', 'activo')->count();

        // Solo con el grupo basta: la sede y el grado salen de él.
        $this->actingAs(User::first())->get("/informes/matricula?anio=2026&grupo={$grupo->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('filtro.grupo', $grupo->id)
                ->where('filtro.grupoCodigo', $grupo->codigo)
                ->where('filtro.sede', $grupo->sede)
                ->where('filtro.grado', $grupo->grado_id)
                ->where('totales.activos', $activos)
                ->has('grupos', 1)
                ->where('opciones', fn ($o) => collect($o)->flatMap(fn ($s) => collect($s['grados'])->flatMap(fn ($g) => $g['grupos']))->pluck('id')->contains($grupo->id)));

        // Un grupo de otro año no existe en este.
        $otro = DB::table('grupos')->where('anio_lectivo_id', '!=', $anioId)->value('id');
        if ($otro) {
            $this->actingAs(User::first())->get("/informes/matricula?anio=2026&grupo={$otro}")->assertNotFound();
        }
        $this->actingAs(User::first())->get('/informes/matricula?anio=2026&grupo=999999')->assertNotFound();
    }

    public function test_el_informe_de_documentos_lista_a_quienes_les_falta_algo()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anioId = DB::table('anios_lectivos')->where('anio', 2026)->value('id');
        $grupo = DB::table('grupos as g')->join('sedes as s', 's.id', '=', 'g.sede_id')->join('grados as gr', 'gr.id', '=', 'g.grado_id')
            ->where('g.anio_lectivo_id', $anioId)->where('gr.numero', 7)->orderBy('g.id')->first(['g.id', 'g.codigo', 'g.grado_id', 's.codigo as sede']);
        $matriculas = DB::table('matriculas')->where('grupo_id', $grupo->id)->where('estado', 'activo')->orderBy('id')->pluck('id');
        $todos = collect(Documentos::lista(7, 'T.I.', null))->mapWithKeys(fn ($d) => [$d['clave'] => 'entregado'])->all();
        // El primero lo trajo todo; el segundo solo debe el SIMAT, que marcó como «no aplica», y la carpeta.
        DB::table('matriculas')->where('id', $matriculas[0])->update(['documentos' => json_encode($todos)]);
        DB::table('matriculas')->where('id', $matriculas[1])->update(['documentos' => json_encode([...$todos, 'simat' => 'no_aplica', 'carpeta' => null])]);

        $this->actingAs(User::first())->get("/informes/documentos?anio=2026&grupo={$grupo->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('informes/documentos')
                ->where('filtro.grupo', $grupo->id)
                ->where('totales.activos', $matriculas->count())
                ->where('totales.completos', 1)
                ->where('totales.pendientes', $matriculas->count() - 1)
                ->where('totales.sinRegistro', $matriculas->count() - 2)
                ->has('grupos', 1)
                ->where('grupos.0.grupo', $grupo->codigo)
                ->has('grupos.0.estudiantes', $matriculas->count() - 1)
                // Bachillerato: sin vacunas. El segundo: N/A en SIMAT y solo le falta la carpeta.
                ->where('grupos.0.estudiantes', fn ($e) => collect($e)->every(fn ($x) => ! array_key_exists('vacunas', (array) $x['estados']))
                    && collect($e)->contains(fn ($x) => $x['faltan'] === 1 && $x['estados']['simat'] === 'no_aplica' && $x['estados']['carpeta'] === 'falta'))
                ->where('documentos', fn ($d) => collect($d)->firstWhere('clave', 'carpeta')['faltan'] === $matriculas->count() - 1));

        // Mismos filtros y alcance que el de matrícula.
        $this->actingAs(User::first())->get('/informes/documentos?anio=2026&sede=XX')->assertNotFound();
    }

    public function test_un_anio_que_no_existe_da_404()
    {
        $this->seed(DatosInicialesSeeder::class);

        $this->actingAs(User::first())->get('/informes/matricula?anio=1990')->assertNotFound();
    }

    public function test_el_excel_solo_con_sesion()
    {
        $this->get('/informes/matricula/excel?anio=2026&sede=P')->assertRedirect('/login');
    }

    public function test_el_excel_de_una_sede_trae_sus_grupos_y_el_consolidado()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anioId = DB::table('anios_lectivos')->where('anio', 2026)->value('id');
        $sedeId = DB::table('sedes')->where('codigo', 'P')->value('id');
        $grupos = DB::table('grupos')->where(['anio_lectivo_id' => $anioId, 'sede_id' => $sedeId])->pluck('codigo');

        $respuesta = $this->actingAs(User::first())->get('/informes/matricula/excel?anio=2026&sede=P');
        $respuesta->assertOk()->assertDownload('PRINCIPAL-2026.xlsx');

        $archivo = tempnam(sys_get_temp_dir(), 'libro');
        file_put_contents($archivo, $respuesta->streamedContent());
        $libro = IOFactory::load($archivo);
        unlink($archivo);

        $hojas = $libro->getSheetNames();
        foreach ($grupos as $codigo) {
            $this->assertContains($codigo, $hojas);
        }
        foreach (['CONSOLIDADO', 'DIRECTORES DE GRUPO', 'NO TOCAR'] as $hoja) {
            $this->assertContains($hoja, $hojas);
        }
        $this->assertNotContains('PEGAR AQUÍ', $hojas);

        // Cada hoja de grupo: una fila por matrícula del grupo y sus totales con las fórmulas del colegio.
        $primero = DB::table('grupos')->where(['anio_lectivo_id' => $anioId, 'sede_id' => $sedeId, 'codigo' => $grupos->first()])->first();
        $matriculas = DB::table('matriculas as m')->join('estudiantes as e', 'e.id', '=', 'm.estudiante_id')
            ->where('m.grupo_id', $primero->id)->whereNull('e.deleted_at');
        $hoja = $libro->getSheetByName($primero->codigo);
        $ultima = 2 + $matriculas->count() + 5;
        $this->assertSame('=SUM(A3:A'.$ultima.')-A'.($ultima + 7), $hoja->getCell('A'.($ultima + 5))->getValue());
        $this->assertSame('=COUNTIF(A3:A'.$ultima.',"R")', $hoja->getCell('A'.($ultima + 9))->getValue());
        $this->assertSame('=B1-A'.($ultima + 3), $hoja->getCell('A1')->getValue());
        $unos = collect(range(3, $ultima))->filter(fn ($r) => $hoja->getCell("A{$r}")->getValue() === 1)->count();
        $activos = (clone $matriculas)->where('m.estado', 'activo')->count();
        $this->assertSame($activos, $unos);

        // Las fórmulas viajan con su resultado: en la «Vista protegida» de Excel no se calculan y se verían en blanco.
        $this->assertEquals($activos, $hoja->getCell('A'.($ultima + 3))->getOldCalculatedValue());
        $this->assertEquals((clone $matriculas)->where('m.estado', 'retirado')->count(), $hoja->getCell('A'.($ultima + 9))->getOldCalculatedValue());
        $this->assertEquals($primero->cupos_proyectados - $activos, $hoja->getCell('A1')->getOldCalculatedValue());

        // CONSOLIDADO apunta a los totales de cada hoja.
        $consolidado = $libro->getSheetByName('CONSOLIDADO');
        $this->assertSame('SEDE PRINCIPAL', $consolidado->getCell('B3')->getValue());
        $this->assertSame("='{$primero->codigo}'!A".($ultima + 5), $consolidado->getCell('E8')->getValue());
        $this->assertIsNumeric($consolidado->getCell('E8')->getOldCalculatedValue());
        $this->assertIsNumeric($consolidado->getCell('B4')->getOldCalculatedValue());
    }

    public function test_el_excel_trae_a_la_madre_y_al_padre_junto_al_acudiente()
    {
        $this->seed(DatosInicialesSeeder::class);
        $anioId = DB::table('anios_lectivos')->where('anio', 2026)->value('id');
        $grupo = DB::table('grupos as g')->join('sedes as s', 's.id', '=', 'g.sede_id')
            ->where('g.anio_lectivo_id', $anioId)->where('s.codigo', 'P')->orderBy('g.id')->first(['g.id', 'g.codigo']);
        // El primero de la lista (número de orden más bajo) es la fila 3.
        $estudiante = DB::table('matriculas as m')->join('estudiantes as e', 'e.id', '=', 'm.estudiante_id')
            ->where('m.grupo_id', $grupo->id)->whereNull('e.deleted_at')
            ->orderByRaw('m.numero_orden is null')->orderBy('m.numero_orden')->orderBy('e.nombre_completo')->value('m.estudiante_id');
        DB::table('padres')->where('estudiante_id', $estudiante)->delete();
        DB::table('padres')->insert([
            ['estudiante_id' => $estudiante, 'parentesco' => 'madre', 'situacion' => 'registrado', 'primer_nombre' => 'Martha', 'segundo_nombre' => null,
                'primer_apellido' => 'Rentería', 'segundo_apellido' => 'Mier', 'numero_documento' => '67000408', 'telefono' => '3187184003',
                'ocupacion' => 'Modista', 'direccion' => 'Calle 73 # 7M-18', 'barrio' => 'Alfonso López', 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estudiante, 'parentesco' => 'padre', 'situacion' => 'fallecido', 'primer_nombre' => null, 'segundo_nombre' => null,
                'primer_apellido' => null, 'segundo_apellido' => null, 'numero_documento' => null, 'telefono' => null,
                'ocupacion' => null, 'direccion' => null, 'barrio' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $respuesta = $this->actingAs(User::first())->get('/informes/matricula/excel?anio=2026&sede=P');
        $archivo = tempnam(sys_get_temp_dir(), 'libro');
        file_put_contents($archivo, $respuesta->streamedContent());
        $hoja = IOFactory::load($archivo)->getSheetByName($grupo->codigo);
        unlink($archivo);

        // Encabezados: el acudiente sigue en AZ–BF; la madre, el padre y al final las observaciones.
        $this->assertSame('NOMBRE DEL ACUDIENTE', $hoja->getCell('AZ1')->getValue());
        $this->assertSame(['MADRE', 'PADRE', 'OBSERVACIONES'], [$hoja->getCell('BG1')->getValue(), $hoja->getCell('BL1')->getValue(), $hoja->getCell('BQ1')->getValue()]);
        $this->assertSame(['NOMBRE', 'CÉDULA', 'TELÉFONO', 'OCUPACIÓN', 'DIRECCIÓN'], array_map(fn ($c) => $hoja->getCell("{$c}2")->getValue(), ['BG', 'BH', 'BI', 'BJ', 'BK']));

        $this->assertSame('Rentería Mier Martha', $hoja->getCell('BG3')->getValue());
        $this->assertEquals(67000408, $hoja->getCell('BH3')->getValue());
        $this->assertEquals(3187184003, $hoja->getCell('BI3')->getValue());
        $this->assertSame('Modista', $hoja->getCell('BJ3')->getValue());
        $this->assertSame('Calle 73 # 7M-18, Alfonso López', $hoja->getCell('BK3')->getValue());
        $this->assertSame('FALLECIDO', $hoja->getCell('BL3')->getValue());
        $this->assertNull($hoja->getCell('BM3')->getValue());
    }

    public function test_el_excel_de_una_sede_que_no_existe_da_404()
    {
        $this->seed(DatosInicialesSeeder::class);

        $this->actingAs(User::first())->get('/informes/matricula/excel?anio=2026&sede=XX')->assertNotFound();
        $this->actingAs(User::first())->get('/informes/matricula/excel?anio=1990&sede=P')->assertNotFound();
    }

    /** El libro de una sede como lo baja la secretaría. */
    private function libro(int $anio, string $sede): Spreadsheet
    {
        $respuesta = $this->actingAs($this->secretaria())->get("/informes/matricula/excel?anio={$anio}&sede={$sede}");
        $respuesta->assertOk();
        $archivo = tempnam(sys_get_temp_dir(), 'libro');
        file_put_contents($archivo, $respuesta->streamedContent());
        $libro = IOFactory::load($archivo);
        unlink($archivo);

        return $libro;
    }

    private function secretaria(): User
    {
        return User::where('rol_id', Rol::where('nombre', 'secretaria')->value('id'))->first()
            ?? User::factory()->create(['rol_id' => Rol::where('nombre', 'secretaria')->value('id')]);
    }

    /** Todo 2026 promovido a 2027: sexto queda sin grupo, décimo sin técnica y undécimo graduado. */
    private function promoverTodo(): void
    {
        $this->seed(DatosInicialesSeeder::class);
        $this->crearGruposDelSiguiente();
        $this->actingAs($this->secretaria())->post('/promociones', ['anio' => 2026])->assertSessionHasNoErrors();
    }

    /** Filas de la hoja con la marca de matriculado (1) en A. */
    private function unos($hoja): int
    {
        return collect($hoja->getRowIterator(3))->filter(fn ($f) => $hoja->getCell('A'.$f->getRowIndex())->getValue() === 1)->count();
    }

    public function test_el_libro_del_anio_planeado_trae_a_los_de_sexto_que_aun_no_tienen_grupo()
    {
        $this->promoverTodo();
        $anio = DB::table('anios_lectivos')->where('anio', 2027)->value('id');
        $sede = DB::table('sedes')->where('codigo', 'LF')->value('id');
        $sinGrupo = DB::table('matriculas')->where(['anio_lectivo_id' => $anio, 'sede_id' => $sede])->whereNull('grupo_id')
            ->where('grado_id', DB::table('grados')->where('numero', 6)->value('id'));
        $this->assertGreaterThan(0, $sinGrupo->count());

        $libro = $this->libro(2027, 'LF');
        $hojas = $libro->getSheetNames();
        $this->assertContains('6° SIN GRUPO', $hojas);
        // Va después de los grupos de sexto y antes de los de séptimo.
        $posicion = array_search('6° SIN GRUPO', $hojas, true);
        $this->assertSame('6-', substr($hojas[$posicion - 1], 0, 2));
        $this->assertSame('7-', substr($hojas[$posicion + 1], 0, 2));

        $hoja = $libro->getSheetByName('6° SIN GRUPO');
        $this->assertSame($sinGrupo->count(), $this->unos($hoja));
        // En la historia de 2027 dice el grado (así lo entiende el importador) y no hay cupo que marcar en rojo.
        $this->assertSame('6°', $hoja->getCell('AE3')->getValue());
        $this->assertNull($hoja->getCell('A1')->getValue());

        // El CONSOLIDADO los cuenta: una fila con la hoja, y entre todas las hojas están todos los matriculados.
        $consolidado = $libro->getSheetByName('CONSOLIDADO');
        $fila = collect($consolidado->getRowIterator(8))->first(fn ($f) => $consolidado->getCell('B'.$f->getRowIndex())->getValue() === '6° SIN GRUPO')->getRowIndex();
        $this->assertEquals($sinGrupo->count(), $consolidado->getCell("G{$fila}")->getOldCalculatedValue());
        $enHojas = collect($hojas)->reject(fn ($h) => in_array($h, ['CONSOLIDADO', 'TOTAL MODALIDADES', 'DIRECTORES DE GRUPO', 'NO TOCAR'], true))
            ->sum(fn ($h) => $this->unos($libro->getSheetByName($h)));
        $this->assertSame(DB::table('matriculas')->where(['anio_lectivo_id' => $anio, 'sede_id' => $sede, 'estado' => 'activo'])->count(), $enHojas);
        // Sin grupo no hay director.
        $this->assertNotContains('6° SIN GRUPO', $libro->getSheetByName('DIRECTORES DE GRUPO')->rangeToArray('B3:B60', null, false, false, false));
    }

    public function test_el_libro_cuenta_a_los_graduados_y_a_los_de_decimo_sin_tecnica()
    {
        $this->promoverTodo();
        $p = DB::table('sedes')->where('codigo', 'P')->value('id');

        // 2026: los de undécimo ya se graduaron, pero estuvieron matriculados ese año.
        $grupo = DB::table('grupos as g')->join('grados as gr', 'gr.id', '=', 'g.grado_id')
            ->where('g.anio_lectivo_id', DB::table('anios_lectivos')->where('anio', 2026)->value('id'))->where('g.sede_id', $p)->where('gr.numero', 11)
            ->orderBy('g.numero')->first(['g.id', 'g.codigo']);
        $graduados = DB::table('matriculas as m')->join('estudiantes as e', 'e.id', '=', 'm.estudiante_id')->whereNull('e.deleted_at')
            ->where('m.grupo_id', $grupo->id)->where('m.estado', 'graduado')->count();
        $this->assertGreaterThan(0, $graduados);
        $this->assertSame($graduados, $this->unos($this->libro(2026, 'P')->getSheetByName($grupo->codigo)));

        // 2027: décimo aún sin técnica; TOTAL MODALIDADES los cuenta en «SIN TÉCNICA» y el grado no queda en 0.
        $anio = DB::table('anios_lectivos')->where('anio', 2027)->value('id');
        $decimo = DB::table('matriculas as m')->join('estudiantes as e', 'e.id', '=', 'm.estudiante_id')->whereNull('e.deleted_at')
            ->where(['m.anio_lectivo_id' => $anio, 'm.sede_id' => $p, 'm.estado' => 'activo'])->whereNull('m.modalidad_id')
            ->where('m.grado_id', DB::table('grados')->where('numero', 10)->value('id'))->where('m.jornada', '!=', 'Sabatina')->count();
        $this->assertGreaterThan(0, $decimo);
        $hoja = $this->libro(2027, 'P')->getSheetByName('TOTAL MODALIDADES');
        $celdas = $hoja->toArray(null, false, false, true);
        $columna = array_search('SIN TÉCNICA', $celdas[2], true);
        $this->assertNotFalse($columna);
        // La primera tabla es la de décimo: su fila TOTAL.
        $total = collect($celdas)->keys()->first(fn ($r) => $celdas[$r]['B'] === 'TOTAL');
        $this->assertEquals($decimo, $hoja->getCell($columna.$total)->getOldCalculatedValue());
    }
}
