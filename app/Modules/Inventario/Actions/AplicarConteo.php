<?php

namespace App\Modules\Inventario\Actions;

use App\Models\ConteoInventario;
use App\Models\ConteoInventarioLinea;
use App\Services\KardexService;
use App\Shared\Attributes\Documentado;
use Illuminate\Support\Facades\DB;

/**
 * Lleva al kardex las líneas del conteo que están listas: sobrante o faltante de
 * conteo con la fecha del conteo, por KardexService, que deja el asiento. Las que
 * cuadran quedan cerradas sin movimiento. Las que están por verificar no se tocan.
 * Todo o nada: si una falla, no se aplica ninguna.
 */
#[Documentado(
    grupo: 'Inventario',
    descripcion: 'Aplica al kardex las líneas listas de un conteo físico; lo que no concuerda queda por verificar.',
    tipo: 'action',
)]
final class AplicarConteo
{
    public function __construct(private KardexService $kardex) {}

    /** @return array{ajustadas:int, cuadradas:int, por_verificar:int} */
    public function handle(ConteoInventario $conteo): array
    {
        return DB::transaction(function () use ($conteo) {
            $cuenta = ['ajustadas' => 0, 'cuadradas' => 0, 'por_verificar' => 0];
            $fecha  = $conteo->fecha->toDateString();

            foreach ($conteo->lineas()->whereNull('aplicada_at')->with('item', 'unidad', 'conteo')->get() as $linea) {
                $e = $linea->evaluar();

                if ($e['estado'] === ConteoInventarioLinea::CUADRA) {
                    $linea->update(['aplicada_at' => now()]);
                    $cuenta['cuadradas']++;
                    continue;
                }

                if ($e['estado'] !== ConteoInventarioLinea::LISTA) {
                    $cuenta['por_verificar']++;
                    continue;
                }

                $sobrante   = $e['diferencia']->isPositive();
                $movimiento = $this->kardex->registrar([
                    'item'            => $linea->item,
                    'motivo'          => $sobrante ? 'ajuste_sobrante' : 'ajuste_faltante',
                    'cantidad'        => (string) $e['diferencia']->abs(),
                    'fecha'           => $fecha,
                    'costo_unitario'  => (string) $e['costo'],
                    'referencia_tipo' => 'ajuste',
                    'referencia_id'   => $linea->id,
                    'documento'       => "Conteo físico del {$conteo->fecha->format('d/m/Y')}",
                ]);

                $linea->update(['inventory_movement_id' => $movimiento->id, 'aplicada_at' => now()]);
                $cuenta['ajustadas']++;
            }

            return $cuenta;
        });
    }
}
