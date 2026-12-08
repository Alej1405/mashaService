<?php

namespace App\Helpers;

use Illuminate\Database\Eloquent\Builder;

/**
 * Búsqueda como la escribe una persona: por palabras, en cualquier orden, sin
 * importar mayúsculas, tildes ni plurales. «tapas rojas» encuentra
 * «28 MM. TAPA ROSCA ROJO»; «acido» encuentra «Ácido cítrico».
 *
 * Cada palabra tiene que aparecer en la columna (todas, no cualquiera).
 */
final class BusquedaPorPalabras
{
    private const CON_TILDE = 'áéíóúüñÁÉÍÓÚÜÑ';
    private const SIN_TILDE = 'aeiouunAEIOUUN';

    public static function aplicar(Builder $query, string $columna, string $texto): Builder
    {
        $columna = $query->getModel()->qualifyColumn($columna);
        $sql = "lower(translate({$columna}, '" . self::CON_TILDE . "', '" . self::SIN_TILDE . "')) like ?";

        foreach (self::palabras($texto) as $palabra) {
            $query->where(function (Builder $q) use ($sql, $palabra) {
                foreach (self::variantes($palabra) as $v) {
                    $q->orWhereRaw($sql, ['%' . addcslashes($v, '%_\\') . '%']);
                }
            });
        }

        return $query;
    }

    /** @return array<int, string> en minúsculas y sin tildes, de 2 letras o más */
    private static function palabras(string $texto): array
    {
        $texto = mb_strtolower(strtr($texto, array_combine(mb_str_split(self::CON_TILDE), mb_str_split(self::SIN_TILDE))));

        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $texto) ?: [], fn ($p) => mb_strlen($p) >= 2));
    }

    /** La palabra, su singular y el otro género: tapas → tapa, sabores → sabor, rojas → roja, rojo. */
    private static function variantes(string $p): array
    {
        $v = [$p];
        if (mb_strlen($p) > 4 && str_ends_with($p, 'es')) {
            $v[] = mb_substr($p, 0, -2);
        }
        if (mb_strlen($p) > 3 && str_ends_with($p, 's')) {
            $v[] = mb_substr($p, 0, -1);
        }
        foreach ($v as $s) {
            if (mb_strlen($s) >= 4 && in_array(mb_substr($s, -1), ['a', 'o'], true)) {
                $v[] = mb_substr($s, 0, -1) . (str_ends_with($s, 'a') ? 'o' : 'a');
            }
        }

        return array_values(array_unique($v));
    }
}
