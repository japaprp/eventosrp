<?php
declare(strict_types=1);

function validPhone(string $value): bool {
    return (bool)preg_match('/^(?:55)?[1-9][0-9][0-9]{8,9}$/D', (string)preg_replace('/\D/', '', $value));
}

/**
 * Aceita atualização parcial: o login com Google envia só o nome, enquanto o
 * celular continua obrigatório apenas na reserva e ao ser informado no perfil.
 */
function profileUpdate(array $input): array {
    $data = [];
    if (array_key_exists('name', $input)) {
        $name = $input['name'];
        if (!is_string($name) || mb_strlen(trim($name)) < 2 || mb_strlen(trim($name)) > 120 || strlen(trim($name)) > 480) {
            throw new InvalidArgumentException('Informe seu nome com pelo menos 2 caracteres.');
        }
        $data['name'] = trim($name);
    }
    if (array_key_exists('phone', $input)) {
        $phone = $input['phone'];
        if (!is_string($phone) || strlen($phone) > 25 || !validPhone($phone)) {
            throw new InvalidArgumentException('Informe um celular válido com DDD.');
        }
        $data['phone'] = trim($phone);
    }
    if ($data === []) throw new InvalidArgumentException('Nenhum dado do perfil foi informado.');
    return $data;
}
