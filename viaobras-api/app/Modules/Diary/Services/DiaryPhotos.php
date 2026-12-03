<?php

namespace App\Modules\Diary\Services;

use App\Models\ConstructionDiary;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\User;
use App\Modules\Registry\Services\DocumentStorage;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use finfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Fotos do RDO (D-P148/D-P149): documentos privados com visibilidade RESTRITA, vinculados ao RDO. Enviadas e removidas
 * por quem lança o RDO, sem permissão de Documentos; só no rascunho; até 30; apenas imagens. Remover desfaz o vínculo
 * e arquiva o documento (o sistema não apaga arquivos).
 */
final class DiaryPhotos
{
    public const MAX = 30;

    private const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(private readonly DocumentStorage $storage) {}

    /** @return Builder<Document> */
    public function of(ConstructionDiary $diary): Builder
    {
        return Document::query()->with('currentVersion')->whereIn('id', DocumentLink::query()->select('document_id')
            ->where('linkable_type', 'construction_diary')->where('linkable_id', $diary->id))->orderBy('id');
    }

    public function add(ConstructionDiary $diary, UploadedFile $file, ?string $caption, User $actor): Document
    {
        if (! in_array((string) (new finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()), self::MIMES, true)) {
            throw ApiException::unprocessable('invalid_file_type', 'Envie uma foto em JPG, PNG ou WebP.');
        }

        return DB::transaction(function () use ($diary, $file, $caption, $actor) {
            $diary = $this->lockDraft($diary);
            if ($this->of($diary)->count() >= self::MAX) {
                throw new DomainRuleException('O RDO aceita até '.self::MAX.' fotos.');
            }

            $document = $this->storage->create([
                'title' => trim((string) $caption) ?: "Foto do RDO nº {$diary->number}",
                'visibility' => 'restricted',
            ], $actor);
            $this->storage->storeVersion($document, $file, $actor);
            $this->storage->link($document, $diary, $actor);

            return $document->load('currentVersion');
        });
    }

    public function remove(ConstructionDiary $diary, Document $document, User $actor): void
    {
        DB::transaction(function () use ($diary, $document, $actor) {
            $diary = $this->lockDraft($diary);
            $link = DocumentLink::query()->where('linkable_type', 'construction_diary')->where('linkable_id', $diary->id)
                ->where('document_id', $document->id)->firstOrFail();
            $this->storage->unlink($document, $link, $actor);
            $this->storage->update($document, ['status' => 'archived'], $actor);
        });
    }

    private function lockDraft(ConstructionDiary $diary): ConstructionDiary
    {
        $locked = ConstructionDiary::query()->whereKey($diary->id)->lockForUpdate()->firstOrFail();
        if (! $locked->isDraft()) {
            throw new DomainRuleException('Fotos só mudam em um RDO em rascunho.');
        }

        return $locked;
    }
}
