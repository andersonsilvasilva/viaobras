<?php

namespace App\Modules\Platform\Services\Ai;

use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente enxuto da API da Anthropic (cliente HTTP do Laravel, sem biblioteca nova). A chave vem sempre por parâmetro
 * e nunca aparece em mensagem de erro, log ou auditoria. A resposta estruturada vem por "uso de ferramenta" forçado:
 * o modelo devolve um objeto no formato pedido em vez de texto livre.
 */
final class AnthropicClient
{
    private const BASE = 'https://api.anthropic.com';

    private const VERSION = '2023-06-01';

    /** Confere a chave (lista de modelos: não gera custo). */
    public function check(string $key): void
    {
        $this->send($key, fn (PendingRequest $http) => $http->get(self::BASE.'/v1/models', ['limit' => 1]), 'Não foi possível validar a chave na Anthropic.', 20);
    }

    /**
     * @param  array<string, mixed>  $schema  JSON Schema do objeto esperado
     * @return array{input: array<string, mixed>, input_tokens: int, output_tokens: int}
     */
    public function structured(string $key, string $model, string $system, string $user, string $toolName, string $toolDescription, array $schema, int $maxTokens, int $timeout): array
    {
        $data = $this->send($key, fn (PendingRequest $http) => $http->post(self::BASE.'/v1/messages', [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
            'tools' => [['name' => $toolName, 'description' => $toolDescription, 'input_schema' => $schema]],
            'tool_choice' => ['type' => 'tool', 'name' => $toolName],
        ]), 'A IA não conseguiu responder agora. Tente novamente em instantes.', $timeout);

        $input = null;
        foreach ((array) ($data['content'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === $toolName && is_array($block['input'] ?? null)) {
                $input = $block['input'];
                break;
            }
        }
        if ($input === null || ($data['stop_reason'] ?? null) === 'max_tokens') {
            throw ApiException::unprocessable('ai_invalid_response', 'A IA devolveu uma resposta incompleta. Descreva a obra com menos detalhes ou tente novamente.');
        }

        return ['input' => $input, 'input_tokens' => (int) ($data['usage']['input_tokens'] ?? 0), 'output_tokens' => (int) ($data['usage']['output_tokens'] ?? 0)];
    }

    /** @return array<string, mixed> */
    private function send(string $key, callable $call, string $failure, int $timeout): array
    {
        try {
            /** @var Response $response */
            $response = $call(Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => self::VERSION])->acceptJson()->timeout($timeout)->connectTimeout(10));
        } catch (ConnectionException) {
            throw ApiException::unprocessable('ai_unreachable', $failure);
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw ApiException::unprocessable('ai_key_rejected', 'A chave da IA foi recusada pela Anthropic.');
        }
        if ($response->failed()) {
            throw ApiException::unprocessable('ai_unavailable', $failure);
        }

        return (array) $response->json();
    }
}
