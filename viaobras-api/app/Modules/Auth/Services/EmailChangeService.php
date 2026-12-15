<?php

namespace App\Modules\Auth\Services;

use App\Models\EmailChangeRequest;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Platform\Mail\PlainTextMail;
use App\Modules\Platform\PlatformAdmin;
use App\Modules\Platform\Services\MailTemplates;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Troca do e-mail de ACESSO pelo próprio usuário: pede com a senha atual, confirma no link enviado ao e-mail NOVO
 * (prova de que a pessoa controla a caixa). O link vale uma vez e por 24 horas; o endereço antigo recebe um aviso.
 */
final class EmailChangeService
{
    public const TTL_HOURS = 24;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly MailTemplates $templates,
    ) {}

    public function request(User $user, string $email, string $password): void
    {
        $email = Str::lower(trim($email));

        if (PlatformAdmin::is($user)) {
            throw ApiException::forbidden('platform_admin_email_locked', 'O e-mail do administrador da plataforma é definido na configuração do servidor e não pode ser trocado aqui.');
        }
        if (! Hash::check($password, $user->password)) {
            throw ApiException::unprocessable('invalid_password', 'A senha atual não confere.');
        }
        if ($email === Str::lower($user->email)) {
            throw ApiException::unprocessable('email_unchanged', 'Este já é o seu e-mail de acesso.');
        }
        $this->assertFree($email);

        $token = Str::random(64);
        $request = DB::transaction(function () use ($user, $email, $token): EmailChangeRequest {
            EmailChangeRequest::query()->where('user_id', $user->getKey())->delete(); // só o último pedido vale

            $request = EmailChangeRequest::query()->create([
                'user_id' => $user->getKey(), 'new_email' => $email, 'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours(self::TTL_HOURS),
            ]);
            $this->audit->record(AuditEvent::ACCOUNT_EMAIL_CHANGE_REQUESTED, userId: $user->getKey(), entityType: 'user', entityId: $user->getKey(),
                metadata: ['new_email_hmac' => AuditLogger::emailHmac($email)]);

            return $request;
        });

        $message = $this->templates->render('email_change', [
            'nome' => $user->name, 'email_novo' => $email,
            'link' => rtrim(config('viaobras.frontend_url'), '/').'/confirm-email?token='.$token,
            'validade' => self::TTL_HOURS.' horas',
        ]);

        try {
            Mail::to($email)->send(new PlainTextMail($message['subject'], $message['body']));
        } catch (Throwable $e) {
            $request->delete();
            Log::error('Falha ao enviar o e-mail de confirmação de troca de e-mail', ['exception' => $e::class]);

            throw ApiException::unprocessable('email_not_sent', 'Não foi possível enviar o e-mail agora. Tente novamente em instantes.');
        }
    }

    /** Confirma pelo link: troca o e-mail, encerra os tokens de API e avisa o endereço antigo. Devolve o e-mail novo. */
    public function confirm(string $token): string
    {
        $old = null;
        $new = DB::transaction(function () use ($token, &$old): string {
            $request = EmailChangeRequest::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();

            if ($request === null || $request->expires_at->isPast()) {
                throw ApiException::unprocessable('invalid_email_change_token', 'O link de confirmação é inválido ou expirou. Peça a troca novamente.');
            }

            $user = User::query()->lockForUpdate()->findOrFail($request->user_id);
            if (PlatformAdmin::is($user)) {
                throw ApiException::forbidden('platform_admin_email_locked', 'O e-mail do administrador da plataforma não pode ser trocado aqui.');
            }
            $this->assertFree($request->new_email, $user);

            $old = $user->email;
            $user->forceFill(['email' => $request->new_email])->save();
            $user->tokens()->delete();
            EmailChangeRequest::query()->where('user_id', $user->getKey())->delete();

            $this->audit->record(AuditEvent::ACCOUNT_EMAIL_CHANGED, userId: $user->getKey(), entityType: 'user', entityId: $user->getKey(),
                metadata: ['old_email_hmac' => AuditLogger::emailHmac($old), 'new_email_hmac' => AuditLogger::emailHmac($request->new_email), 'tokens_revoked' => true]);

            return $request->new_email;
        });

        $this->notifyOldAddress((string) $old, $new);

        return $new;
    }

    private function assertFree(string $email, ?User $except = null): void
    {
        $taken = User::query()->whereRaw('LOWER(email) = ?', [Str::lower($email)])
            ->when($except, fn ($q) => $q->whereKeyNot($except->getKey()))->exists();

        if ($taken) {
            throw ApiException::unprocessable('email_taken', 'Já existe uma conta com este e-mail.');
        }
    }

    private function notifyOldAddress(string $old, string $new): void
    {
        try {
            Mail::to($old)->send(new PlainTextMail(
                'Seu e-mail de acesso ao ViaObras foi alterado',
                "Olá,\n\nO e-mail de acesso da sua conta no ViaObras foi alterado para {$new}.\n\nA partir de agora, entre com o novo e-mail. Se você não fez esta alteração, fale com o administrador da sua organização.\n\n— ViaObras",
            ));
        } catch (Throwable $e) {
            Log::warning('Falha ao avisar o endereço antigo da troca de e-mail', ['exception' => $e::class]);
        }
    }
}
