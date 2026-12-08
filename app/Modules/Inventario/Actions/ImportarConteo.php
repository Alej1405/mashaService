<?php

namespace App\Modules\Inventario\Actions;

use App\Models\ConteoInventario;
use App\Models\InventoryItem;
use App\Models\MeasurementUnit;
use App\Shared\Attributes\Documentado;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Carga las líneas de un conteo desde un CSV (separado por «;» o «,»):
 *
 *   producto ; cantidad ; unidad ; ítem del ERP (id o código, opcional)
 *
 * La unidad se busca por abreviatura o nombre entre las de la empresa. Todo lo
 * importado llega SIN confirmar: una persona confirma cada emparejamiento.
 */
#[Documentado(
    grupo: 'Inventario',
    descripcion: 'Importa las líneas de un conteo físico desde un CSV; llegan por verificar.',
    tipo: 'action',
)]
final class ImportarConteo
{
    /** @return int líneas importadas */
    public function handle(ConteoInventario $conteo, string $ruta): int
    {
        $texto = file_get_contents($ruta);
        if ($texto === false || trim($texto) === '') {
            throw new RuntimeException('El archivo está vacío.');
        }
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);   // BOM de Excel
        $sep   = substr_count(strtok($texto, "\n"), ';') > 0 ? ';' : ',';

        $unidades = MeasurementUnit::withoutGlobalScopes()->where('empresa_id', $conteo->empresa_id)->get();
        $lineas   = [];

        foreach (preg_split('/\r\n|\n|\r/', $texto) as $n => $fila) {
            $c = array_map(fn ($v) => trim((string) $v), str_getcsv($fila, $sep, '"', ''));
            if (count($c) < 2 || $c[0] === '') {
                continue;
            }

            $cantidad = self::numero($c[1]);
            if ($cantidad === null) {
                if ($n === 0) {
                    continue;   // encabezado
                }
                throw new RuntimeException('Fila ' . ($n + 1) . ": la cantidad «{$c[1]}» no es un número.");
            }

            $unidad = filled($c[2] ?? null)
                ? $unidades->first(fn ($u) => mb_strtolower($u->abreviatura) === mb_strtolower($c[2]) || mb_strtolower($u->nombre) === mb_strtolower($c[2]))
                : null;

            $lineas[] = [
                'descripcion'         => mb_substr($c[0], 0, 255),
                'cantidad'            => $cantidad,
                'measurement_unit_id' => $unidad?->id,
                'inventory_item_id'   => $this->item($conteo->empresa_id, $c[3] ?? null),
                'confirmado'          => false,
                'nota'                => filled($c[2] ?? null) && ! $unidad ? "Unidad del archivo: «{$c[2]}»." : null,
            ];
        }

        if ($lineas === []) {
            throw new RuntimeException('El archivo no tiene líneas con producto y cantidad.');
        }

        DB::transaction(fn () => $conteo->lineas()->createMany($lineas));

        return count($lineas);
    }

    private function item(int $empresaId, ?string $ref): ?int
    {
        if (blank($ref)) {
            return null;
        }

        return InventoryItem::withoutGlobalScopes()->where('empresa_id', $empresaId)
            ->where(fn ($q) => ctype_digit($ref) ? $q->where('id', (int) $ref)->orWhere('codigo', $ref) : $q->where('codigo', $ref))
            ->value('id');
    }

    /** «1.000,5», «1000.5» o «0,919» → número; lo demás, null. */
    private static function numero(string $v): ?float
    {
        $v = str_replace(' ', '', $v);
        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }

        return is_numeric($v) ? (float) $v : null;
    }
}
