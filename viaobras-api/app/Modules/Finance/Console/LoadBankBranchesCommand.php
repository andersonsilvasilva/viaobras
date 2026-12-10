<?php

namespace App\Modules\Finance\Console;

use App\Models\Bank;
use App\Models\BankBranch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LoadBankBranchesCommand extends Command
{
    protected $signature = 'viaobras:load-bank-branches {file? : CSV compactado; o padrão vem com o sistema}';

    protected $description = 'Carrega/atualiza bancos e agências (idempotente; nunca apaga).';

    public function handle(): int
    {
        $file = $this->argument('file') ?? resource_path('data/bank_branches.csv.gz');
        $handle = is_file($file) ? gzopen($file, 'r') : false;
        if ($handle === false) {
            throw new RuntimeException("Arquivo não encontrado: {$file}");
        }

        $header = fgetcsv($handle, escape: '');
        $banks = [];
        $branches = [];
        while (($line = fgetcsv($handle, escape: '')) !== false) {
            $row = array_combine($header, $line);
            $banks[$row['bank_code']] = ['code' => $row['bank_code'], 'name' => $row['bank_name'], 'segment' => $row['segment'] ?: null];
            $branches[] = $row;
        }
        gzclose($handle);

        DB::transaction(function () use ($banks, $branches) {
            Bank::query()->upsert(array_values($banks), ['code'], ['name', 'segment']);
            $ids = Bank::query()->pluck('id', 'code');

            foreach (array_chunk($branches, 1000) as $chunk) {
                $rows = array_map(function (array $row) use ($ids) {
                    $bankId = $ids[$row['bank_code']];
                    unset($row['bank_code'], $row['bank_name'], $row['segment']);

                    return ['bank_id' => $bankId, ...array_map(fn (string $v) => $v === '' ? null : $v, $row)];
                }, $chunk);
                BankBranch::query()->upsert($rows, ['cnpj']);
            }
        });

        $this->info(sprintf('Bancos: %d. Agências: %d.', count($banks), count($branches)));

        return self::SUCCESS;
    }
}
