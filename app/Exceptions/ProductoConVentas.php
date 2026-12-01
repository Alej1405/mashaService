<?php

namespace App\Exceptions;

/** Se intentó eliminar un producto que ya generó ventas o pedidos. */
class ProductoConVentas extends \RuntimeException
{
}
