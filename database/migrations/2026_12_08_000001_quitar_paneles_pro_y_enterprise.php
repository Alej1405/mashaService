<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Los paneles Pro y Enterprise salen del sistema: repetían el panel App y
 * nadie los usaba. Sus filas en plan_panel y panel_modules caen en cascada y
 * empresas.panel_id queda en null. Los planes comerciales pro y enterprise siguen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('panels')->whereIn('key', ['pro', 'enterprise'])->delete();
    }

    public function down(): void
    {
        // Lo eliminado no se restaura.
    }
};
