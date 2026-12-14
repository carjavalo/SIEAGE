<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lo que se le puede permitir a cada rol desde Usuarios → Roles y permisos.
 * Cada clave es también una regla (Gate) con el mismo nombre: las rutas y las
 * pantallas preguntan por la clave, nunca por el nombre del rol. Qué claves
 * tiene cada rol se guarda en rol_permiso; el administrador las tiene todas
 * siempre, para que nunca se pierda el acceso. Roles y permisos (SOLO_SUPER)
 * no se reparte: es del super administrador.
 */
final class Permisos
{
    /** Por área, en el orden de la pantalla: clave => [nombre, para qué sirve]. */
    public const AREAS = [
        'Estudiantes' => [
            'ver-estudiantes' => ['Ver estudiantes', 'La lista de estudiantes, su ficha y su historial.'],
            'editar-estudiantes' => ['Corregir datos', 'Los datos del estudiante y de sus acudientes.'],
            'deshabilitar-matriculas' => ['Deshabilitar matrículas', 'Retirar una matrícula o volver a habilitarla.'],
            'promover-estudiantes' => ['Promover', 'Pasar estudiantes al grado siguiente.'],
            'constancias' => ['Constancias', 'Sacar constancias de estudio, una o varias.'],
            'actas-grado' => ['Actas de grado', 'Imprimir las actas y diplomas de undécimo y llenar los datos del grado.'],
        ],
        'Inscritos' => [
            'ver-inscritos' => ['Ver inscritos', 'Las inscripciones que llegan del formulario.'],
            'matricular' => ['Matricular', 'Revisar padres y documentos, elegir grupo y matricular.'],
            'exportar-inscritos' => ['Descargar inscritos en Excel', 'El Excel de inscritos con todo lo del formulario: salud (EPS, SISBÉN, discapacidad), residencia, acudiente, madre y padre.'],
        ],
        'Notas y boletines' => [
            'escribir-boletines' => ['Poner notas de transición', 'Escribir la valoración de cada niño en su boletín, copiarla a otros e imprimir los boletines.'],
            'configurar-boletines' => ['Firmas, jornada y periodo', 'Quién firma el boletín y cómo sale la jornada. Con todas las sedes, también qué periodo se está calificando.'],
        ],
        'Sedes y grupos' => [
            'todas-las-sedes' => ['Ver todas las sedes', 'Estudiantes, inscritos y grupos de todas las sedes. Apagado, cada persona ve solo las que tiene marcadas en Usuarios.'],
            'ver-sedes' => ['Ver sedes', 'Las sedes con sus grupos.'],
            'gestionar-sedes' => ['Crear y cambiar sedes y grupos', 'Agregar, editar y quitar sedes y grupos.'],
            'cambiar-cupos' => ['Cambiar cupos', 'Cuántos estudiantes caben en cada grupo.'],
        ],
        'Informes e importación' => [
            'informes' => ['Informe de matrícula', 'Ver el informe y descargarlo en Excel.'],
            'importar-datos' => ['Importar datos', 'Subir archivos de otros sistemas.'],
        ],
        'Administración' => [
            'gestionar-usuarios' => ['Usuarios', 'Crear y cambiar usuarios, sus claves y sus sedes.'],
        ],
    ];

    /**
     * Lo que solo puede el super administrador (el equipo de SIEAGE): no se reparte
     * en Roles y permisos, ni siquiera al administrador. También es una regla (Gate).
     */
    public const SOLO_SUPER = [
        'gestionar-roles' => ['Roles y permisos', 'Crear roles y decidir qué puede hacer cada uno.'],
    ];

    /** Permisos que solo sirven junto con otro (para corregir datos hay que poder ver al estudiante). */
    public const REQUIERE = [
        'editar-estudiantes' => 'ver-estudiantes',
        'deshabilitar-matriculas' => 'ver-estudiantes',
        'promover-estudiantes' => 'ver-estudiantes',
        'constancias' => 'ver-estudiantes',
        'actas-grado' => 'ver-estudiantes',
        'matricular' => 'ver-inscritos',
        'exportar-inscritos' => 'ver-inscritos',
        'configurar-boletines' => 'escribir-boletines',
        'gestionar-sedes' => 'ver-sedes',
    ];

    /** La primera pantalla de cada permiso, en el orden en que se busca dónde empezar. */
    private const INICIO = [
        'ver-estudiantes' => '/estudiantes',
        'ver-inscritos' => '/inscritos',
        'escribir-boletines' => '/boletines',
        'ver-sedes' => '/sedes',
        'informes' => '/informes/matricula',
        'importar-datos' => '/dashboard',
        'gestionar-usuarios' => '/usuarios',
        'gestionar-roles' => '/usuarios/roles',
    ];

    /** @return list<string> */
    public static function claves(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::AREAS)));
    }

    /** Todas las reglas: las que se reparten por rol y las del super administrador. @return list<string> */
    public static function reglas(): array
    {
        return [...self::claves(), ...array_keys(self::SOLO_SUPER)];
    }

    /**
     * Lo que puede hacer el usuario: el super administrador, todo; el
     * administrador, todo lo que se reparte por rol; inactivo o sin rol, nada.
     * Se lee una vez por petición.
     *
     * @return list<string>
     */
    public static function de(?User $user): array
    {
        if (! $user || ! $user->activo || ! $user->rol_id) {
            return [];
        }
        if ($user->esSuperAdministrador()) {
            return self::reglas();
        }
        if ($user->esAdministrador()) {
            return self::claves();
        }

        $clave = "permisos.{$user->id}";
        $guardados = request()->attributes->get($clave);
        if ($guardados === null) {
            $guardados = DB::table('rol_permiso')->where('rol_id', $user->rol_id)->pluck('permiso')->all();
            request()->attributes->set($clave, $guardados);
        }

        return array_values(array_intersect(self::claves(), $guardados));
    }

    public static function tiene(?User $user, string $permiso): bool
    {
        return in_array($permiso, self::de($user), true);
    }

    /** Lo que se guarda para un rol: solo claves conocidas, cada una con la que necesita. */
    public static function completar(array $permisos): array
    {
        $permisos = array_intersect(self::claves(), $permisos);
        foreach (self::REQUIERE as $permiso => $base) {
            if (in_array($permiso, $permisos, true)) {
                $permisos[] = $base;
            }
        }

        return array_values(array_intersect(self::claves(), array_unique($permisos)));
    }

    /** Dónde empieza: la primera pantalla que puede abrir (al entrar, o en «/»). */
    public static function inicio(?User $user): string
    {
        foreach (self::INICIO as $permiso => $url) {
            if (self::tiene($user, $permiso)) {
                return $url;
            }
        }

        return '/settings/profile';
    }

    /** Olvida lo leído en esta petición (después de cambiar los permisos de un rol). */
    public static function olvidar(): void
    {
        foreach (array_keys(request()->attributes->all()) as $clave) {
            if (str_starts_with($clave, 'permisos.')) {
                request()->attributes->remove($clave);
            }
        }
    }
}
