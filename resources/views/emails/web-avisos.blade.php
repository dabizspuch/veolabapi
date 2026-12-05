Hola:

@if ($total === 1)
Tienes un informe nuevo en Veolab Web:
@else
Tienes {{ $total }} informes nuevos en Veolab Web:
@endif

@foreach ($informes as $i)
· {!! $i['linea'] !!}
  {!! $i['url'] !!}

@endforeach
@if ($resto > 0)
Y {{ $resto }} más: {!! $nuevos !!}

@endif
Para {{ $total === 1 ? 'verlo' : 'verlos' }} entra con tu cuenta.

Recibes este aviso porque lo tienes activado en Veolab Web. Puedes cambiarlo en Mi cuenta:
{!! $cuenta !!}

Veolab Web · SPUCH
