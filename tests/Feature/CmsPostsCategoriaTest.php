<?php

namespace Tests\Feature;

use App\Models\CmsPost;
use App\Models\Empresa;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * La API del blog entrega categoría, resumen y destacada: con eso una web
 * arma su portafolio desde el blog (Zeta Creative).
 */
class CmsPostsCategoriaTest extends TestCase
{
    use DatabaseTransactions;

    public function test_posts_y_all_traen_categoria_resumen_y_destacada(): void
    {
        $empresa = Empresa::create([
            'name' => 'Estudio de prueba', 'slug' => 'estudio-' . uniqid(),
            'email' => 'estudio@prueba.ec', 'activo' => true, 'plan' => 'basic',
        ]);
        $token = $empresa->createToken('cms-api')->plainTextToken;

        CmsPost::withoutGlobalScopes()->create([
            'empresa_id' => $empresa->id, 'titulo' => 'Carrera Uyumbicho', 'slug' => 'carrera-uyumbicho',
            'contenido' => '<p>Cobertura de la carrera.</p>', 'serie' => 'Fotografía',
            'resumen' => 'Fotografía deportiva de la carrera.', 'destacado' => true,
            'activo' => true, 'publicado_en' => now(),
        ]);

        $cabeceras = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $this->getJson("/api/cms/{$empresa->slug}/posts", $cabeceras)
            ->assertOk()
            ->assertJsonPath('0.serie', 'Fotografía')
            ->assertJsonPath('0.resumen', 'Fotografía deportiva de la carrera.')
            ->assertJsonPath('0.destacado', true);

        $this->getJson("/api/cms/{$empresa->slug}/all", $cabeceras)
            ->assertOk()
            ->assertJsonPath('noticias.0.serie', 'Fotografía');

        $this->getJson("/api/cms/{$empresa->slug}/posts/carrera-uyumbicho", $cabeceras)
            ->assertOk()
            ->assertJsonPath('destacado', true);
    }
}
