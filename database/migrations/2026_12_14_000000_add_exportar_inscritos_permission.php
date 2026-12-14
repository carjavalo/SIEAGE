<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Descargar inscritos en Excel (ver App\Support\Permisos): ahora el archivo lleva
 * la EPS y los datos de la madre y el padre. Coordinación y Secretaría, que ya lo
 * bajaban, lo siguen bajando. El docente, que también ve inscritos, ya no.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('roles')->whereIn('nombre', ['coordinacion', 'secretaria'])->pluck('id') as $rol) {
            DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $rol, 'permiso' => 'exportar-inscritos']);
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'exportar-inscritos')->delete();
    }
};
