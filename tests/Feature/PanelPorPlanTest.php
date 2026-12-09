<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Operaciones se abre por rol y además por plan: un admin de una empresa
 * con plan basic ve el CMS, pero no Operaciones (plan_panel: pro y enterprise).
 */
class PanelPorPlanTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // La base de pruebas no trae los catálogos: se crean como en producción.
        $operaciones = \App\Models\Panel::firstOrCreate(
            ['key' => 'operaciones'],
            ['name' => 'Operaciones', 'path' => 'operaciones', 'activo' => true],
        );
        $pro = \App\Models\ServicePlan::firstOrCreate(['key' => 'pro'], ['nombre' => 'Plan Pro']);
        $operaciones->servicePlans()->syncWithoutDetaching([$pro->id]);

        \App\Models\Panel::firstOrCreate(['key' => 'cms'], ['name' => 'CMS', 'path' => 'cms', 'activo' => true]);
    }

    private function adminDe(string $plan): array
    {
        $empresa = Empresa::create([
            'name' => "Empresa {$plan}", 'slug' => "empresa-{$plan}-" . uniqid(),
            'email' => "{$plan}@prueba.ec", 'activo' => true, 'plan' => $plan,
        ]);

        $usuario = User::create([
            'name' => 'Admin', 'email' => 'admin-' . uniqid() . '@prueba.ec',
            'password' => bcrypt('secreto'), 'empresa_id' => $empresa->id,
        ]);
        $usuario->empresasAcceso()->attach($empresa->id, ['rol' => 'admin_empresa']);

        return [$usuario, $empresa];
    }

    public function test_plan_basic_ve_el_cms_y_no_operaciones(): void
    {
        [$usuario, $empresa] = $this->adminDe('basic');

        $this->assertTrue($usuario->canAccessPanel(Filament::getPanel('cms')));
        $this->assertFalse($usuario->canAccessPanel(Filament::getPanel('operaciones')));
        $this->assertCount(0, $usuario->getTenants(Filament::getPanel('operaciones')));

        Filament::setCurrentPanel(Filament::getPanel('operaciones'));
        $this->assertFalse($usuario->canAccessTenant($empresa));
    }

    public function test_plan_pro_si_abre_operaciones(): void
    {
        [$usuario, $empresa] = $this->adminDe('pro');

        $this->assertTrue($usuario->canAccessPanel(Filament::getPanel('operaciones')));
        $this->assertTrue($usuario->getTenants(Filament::getPanel('operaciones'))->contains('id', $empresa->id));

        Filament::setCurrentPanel(Filament::getPanel('operaciones'));
        $this->assertTrue($usuario->canAccessTenant($empresa));
    }
}
