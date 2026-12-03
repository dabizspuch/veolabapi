<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * La raíz no tiene contenido propio: redirige a la web de Spuch.
     */
    public function test_la_raiz_redirige_a_la_web_de_spuch(): void
    {
        $this->get('/')->assertRedirect('https://spuch.com');
    }
}
