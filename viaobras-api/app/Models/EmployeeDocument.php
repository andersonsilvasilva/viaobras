<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Item da ficha de documentos do funcionário (RH). Os arquivos são Documentos ligados a este item. */
class EmployeeDocument extends Model
{
    use BelongsToTenant;

    /** Documentos pedidos na admissão; a ficha sempre os mostra, mesmo sem nada preenchido. */
    public const DEFAULT_NAMES = [
        'RG', 'CPF', 'CNH', 'Ficha de registro assinada', 'ASO admissional', 'ASO mudança de função', 'ASO periódico',
        'Título de eleitor', 'Cartão do SUS', 'Comprovante de vacinação', 'Comprovante de escolaridade', 'CTPS (digital e física)', 'Certidão de nascimento', 'PIS', 'Comprovante de endereço',
        'Certificado de reservista', 'PCMSO', 'PPRA/PGR', 'Documentos de segurança do trabalho',
        'Certidão de casamento ou união estável', 'RG e CPF do cônjuge ou companheiro(a)',
        'Cartão de vacina dos filhos menores de 14 anos', 'CPF dos filhos menores de 18 anos',
    ];

    protected $fillable = ['employee_id', 'name', 'description', 'expires_at', 'checked', 'removed'];

    protected $attributes = ['checked' => false, 'removed' => false];

    protected function casts(): array
    {
        return ['expires_at' => 'date', 'checked' => 'boolean', 'removed' => 'boolean'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
