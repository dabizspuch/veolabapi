<?php

namespace Tests\Feature;

use Tests\TestCase;

/** CORS (config/cors.php y VeolabCors): Veolab Web solo desde su origen; las rutas con token, abiertas. */
class CorsTest extends TestCase
{
    private function preflight(string $ruta, string $origen)
    {
        return $this->call('OPTIONS', $ruta, [], [], [], [
            'HTTP_ORIGIN' => $origen, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token',
        ]);
    }

    public function test_veolab_web_solo_admite_su_origen_y_con_credenciales(): void
    {
        $this->preflight('/api/web/login', 'https://veolab.es')
            ->assertHeader('Access-Control-Allow-Origin', 'https://veolab.es')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        foreach (['/api/web/login', '/api/web/mensajes', '/api/tienda/abc/pedidos', '/sanctum/csrf-cookie'] as $ruta) {
            // Con un solo origen permitido, la cabecera lleva siempre ese origen: el navegador no deja
            // leer la respuesta (ni mandar la cookie) desde ningún otro
            $this->assertNotPermitido($this->preflight($ruta, 'https://ajeno.example'), 'https://ajeno.example', $ruta);
        }
    }

    public function test_los_origenes_de_desarrollo_no_valen_fuera_de_local(): void
    {
        $this->assertNotPermitido($this->preflight('/api/web/login', 'http://localhost:5173'), 'http://localhost:5173', 'localhost');
    }

    private function assertNotPermitido($respuesta, string $origen, string $que): void
    {
        $permitido = $respuesta->headers->get('Access-Control-Allow-Origin');
        $this->assertNotSame($origen, $permitido, $que);
        $this->assertNotSame('*', $permitido, $que);
    }

    public function test_las_rutas_con_token_siguen_abiertas_sin_credenciales(): void
    {
        foreach (['/api/v2/clientes', '/api/login'] as $ruta) {
            $respuesta = $this->preflight($ruta, 'https://ajeno.example')->assertHeader('Access-Control-Allow-Origin', '*');
            $this->assertFalse($respuesta->headers->has('Access-Control-Allow-Credentials'), $ruta);
        }
    }
}
