<?php

namespace App\Modules\Notifications\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Conversa com a Evolution API (instância do ViaObras). O token é o da INSTÂNCIA, nunca a chave geral do servidor.
 * Tudo que envia aviso é "melhor esforço": quem chama trata a falha sem atrapalhar a operação.
 */
final class WhatsappGateway
{
    public function configured(): bool
    {
        return filled(config('viaobras.whatsapp.url')) && filled(config('viaobras.whatsapp.instance')) && filled(config('viaobras.whatsapp.token'));
    }

    /** @return 'open'|'connecting'|'close'|'unavailable' */
    public function state(): string
    {
        if (! $this->configured()) {
            return 'unavailable';
        }
        try {
            $state = $this->client()->get("/instance/connectionState/{$this->instance()}")->throw()->json('instance.state');

            return in_array($state, ['open', 'connecting'], true) ? $state : 'close';
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    /** @return array{qr: ?string, code: ?string} */
    public function qr(): array
    {
        $json = $this->client()->get("/instance/connect/{$this->instance()}")->throw()->json();

        return ['qr' => $json['base64'] ?? null, 'code' => $json['pairingCode'] ?? null];
    }

    /** Número do celular conectado (só dígitos) ou null. */
    public function owner(): ?string
    {
        try {
            $jid = $this->client()->get('/instance/fetchInstances', ['instanceName' => config('viaobras.whatsapp.instance')])->throw()->json('0.ownerJid');

            return is_string($jid) ? explode('@', $jid)[0] : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function logout(): void
    {
        $this->client()->delete("/instance/logout/{$this->instance()}")->throw();
    }

    /** @throws RuntimeException se não estiver ligado ou o envio falhar */
    public function send(string $to, string $text): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('WhatsApp não configurado.');
        }
        $this->client()->post("/message/sendText/{$this->instance()}", ['number' => $to, 'text' => $text])->throw();
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('viaobras.whatsapp.url'), '/'))
            ->withHeaders(['apikey' => (string) config('viaobras.whatsapp.token')])
            ->acceptJson()->timeout(15);
    }

    private function instance(): string
    {
        return rawurlencode((string) config('viaobras.whatsapp.instance'));
    }
}
