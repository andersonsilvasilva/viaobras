<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\DocumentLink;
use App\Models\HrFolder;
use App\Models\HrFolderFile;
use App\Modules\Hr\Http\Requests\FolderFileRequest;
use App\Modules\Hr\Http\Requests\FolderRequest;
use App\Modules\Registry\Services\DocumentStorage;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Supplies\Services\LocalDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** RH → Documentos: pastas e os itens de cada uma. Pasta com item de validade passada aparece como vencida. */
class FolderController extends Controller
{
    public function __construct(private readonly RegistryService $registry, private readonly DocumentStorage $storage) {}

    public function index(): JsonResponse
    {
        $folders = HrFolder::query()->with('files')->orderBy('name')->get();
        $attached = $this->attachments($folders->flatMap->files);

        return response()->json(['data' => $folders->map(fn (HrFolder $f) => $this->present($f, $attached))->all()]);
    }

    public function show(string $uuid): JsonResponse
    {
        $folder = $this->find($uuid)->load(['files' => fn ($q) => $q->orderBy('name')]);
        $attached = $this->attachments($folder->files);

        return response()->json(['data' => [
            ...$this->present($folder, $attached),
            'files' => $folder->files->map(fn (HrFolderFile $f) => $this->presentFile($f, $attached))->all(),
        ]]);
    }

    public function store(FolderRequest $request): JsonResponse
    {
        $folder = $this->registry->create(new HrFolder, $request->validated(), $request->user());

        return response()->json(['data' => ['uuid' => $folder->uuid]], 201);
    }

    public function update(FolderRequest $request, string $uuid): JsonResponse
    {
        $this->registry->update($this->find($uuid), $request->validated(), $request->user());

        return response()->json(null, 204);
    }

    /** Cópia da pasta com os mesmos itens; os arquivos são os mesmos Documentos, ligados também à cópia. */
    public function duplicate(Request $request, string $uuid): JsonResponse
    {
        $source = $this->find($uuid)->load('files');
        $base = mb_substr($source->name, 0, 105);
        $name = "{$base} (cópia)";
        for ($n = 2; HrFolder::query()->where('name', $name)->exists(); $n++) {
            $name = "{$base} (cópia {$n})";
        }

        $copy = DB::transaction(function () use ($request, $source, $name) {
            $copy = $this->registry->create(new HrFolder, ['name' => $name], $request->user());
            foreach ($source->files as $file) {
                $new = $this->registry->create(new HrFolderFile, [...$file->only(['name', 'description', 'expires_at']), 'folder_id' => $copy->id], $request->user());
                foreach (DocumentLink::query()->with('document')->where('linkable_type', 'hr_folder_file')->where('linkable_id', $file->id)->get() as $link) {
                    $this->storage->link($link->document, $new, $request->user());
                }
            }

            return $copy;
        });

        return response()->json(['data' => ['uuid' => $copy->uuid]], 201);
    }

    /** Apaga a pasta e os itens; os arquivos continuam guardados em Documentos. */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $folder = $this->find($uuid)->load('files');

        DB::transaction(function () use ($request, $folder) {
            foreach ($folder->files as $file) {
                $this->removeFile($file, $request);
            }
            $this->registry->delete($folder, $request->user());
        });

        return response()->json(null, 204);
    }

    public function storeFile(FolderFileRequest $request, string $uuid): JsonResponse
    {
        $file = $this->registry->create(new HrFolderFile, [...$request->validated(), 'folder_id' => $this->find($uuid)->id], $request->user());

        return response()->json(['data' => $this->presentFile($file, collect())], 201);
    }

    public function updateFile(FolderFileRequest $request, string $uuid, int $id): JsonResponse
    {
        $file = $this->registry->update($this->file($uuid, $id), $request->validated(), $request->user());

        return response()->json(['data' => $this->presentFile($file, $this->attachments(collect([$file])))]);
    }

    public function destroyFile(Request $request, string $uuid, int $id): JsonResponse
    {
        $file = $this->file($uuid, $id);
        DB::transaction(fn () => $this->removeFile($file, $request));

        return response()->json(null, 204);
    }

    private function removeFile(HrFolderFile $file, Request $request): void
    {
        DocumentLink::query()->where('linkable_type', 'hr_folder_file')->where('linkable_id', $file->id)->delete();
        $this->registry->delete($file, $request->user());
    }

    private function find(string $uuid): HrFolder
    {
        return HrFolder::query()->where('uuid', $uuid)->firstOrFail();
    }

    private function file(string $uuid, int $id): HrFolderFile
    {
        return HrFolderFile::query()->where('folder_id', $this->find($uuid)->id)->findOrFail($id);
    }

    /**
     * @param  Collection<int, HrFolderFile>  $files
     * @return Collection<int, int> quantos arquivos cada item tem
     */
    private function attachments(Collection $files): Collection
    {
        return DocumentLink::query()->where('linkable_type', 'hr_folder_file')->whereIn('linkable_id', $files->pluck('id'))
            ->get(['linkable_id'])->countBy('linkable_id');
    }

    private function present(HrFolder $folder, Collection $attached): array
    {
        $today = LocalDay::today();

        return [
            'uuid' => $folder->uuid,
            'name' => $folder->name,
            'expired' => $folder->files->contains(fn (HrFolderFile $f) => $f->expires_at !== null && $f->expires_at->toDateString() < $today),
            'attachments' => $folder->files->sum(fn (HrFolderFile $f) => $attached->get($f->id, 0)),
        ];
    }

    private function presentFile(HrFolderFile $file, Collection $attached): array
    {
        return [
            'id' => $file->id, 'name' => $file->name, 'description' => $file->description,
            'expires_at' => $file->expires_at?->toDateString(), 'attachments' => $attached->get($file->id, 0),
        ];
    }
}
