<?php

declare(strict_types=1);

// Sin sesión, una ruta con auth:sanctum responde 401 y nunca 500, aunque el pedido no pida JSON (0.67.0).

it('responde 401 en JSON a la API sin sesión aunque no pida JSON', function (): void {
    $this->get('/api/me', ['Accept' => 'text/html'])
        ->assertStatus(401)
        ->assertJson(['message' => 'Unauthenticated.']);
});

it('responde 401 a la API sin sesión cuando pide JSON', function (): void {
    $this->getJson('/api/me')->assertStatus(401);
});
