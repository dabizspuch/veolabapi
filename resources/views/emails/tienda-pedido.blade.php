{!! __('tienda.hola') !!}

{!! __($pagado ? 'tienda.pagado' : 'tienda.recibido', ['pedido' => $pedido, 'laboratorio' => $laboratorio]) !!}
@if ($pruebas)
{!! __('tienda.pruebas') !!}
@endif

@foreach ($lineas as $linea)
· {!! $linea !!}
@endforeach

@foreach ($importes as $importe)
{!! $importe !!}
@endforeach
@if ($nota_impuestos)
{!! __('tienda.'.$nota_impuestos) !!}
@endif

@if ($pago)
{!! __('tienda.como_pagar') !!}
{!! __('tienda.'.$pago, ['pedido' => $pedido]) !!}
@if ($pago === 'transferencia')

{!! $instrucciones !!}
@endif

@endif
{!! __('tienda.tu_pedido') !!}
{!! __('tienda.'.$siguiente) !!}

{!! $url !!}

{!! __('tienda.guarda') !!}

{!! __('tienda.dudas') !!}
@foreach ($contacto as $dato)
{!! $dato !!}
@endforeach

{!! __('tienda.ajeno') !!}
