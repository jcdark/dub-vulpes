<?php

/**
 * Patch de compatibilidade — nativephp/desktop 2.2.1 (remover quando o
 * upstream corrigir):
 *
 * FreshCommand e WipeDatabaseCommand definem apenas `protected $name`, mas
 * herdam `$signature` dos comandos base do Laravel — e no Laravel o
 * `$signature` tem precedência, então os comandos resolvem como
 * `migrate:fresh`/`db:wipe` em vez de `native:...`. O Symfony então lança
 * "registered under multiple names" em `artisan list`/`tinker`.
 *
 * A correção é a mesma que o pacote já aplica no próprio MigrateCommand:
 * prefixar o $signature herdado no construtor.
 *
 * Idempotente: roda no post-autoload-dump e pula arquivos já corrigidos.
 */
$patches = [
    'src/Commands/FreshCommand.php' => [
        'search' => "    protected \$name = 'native:migrate:fresh';",
        'replace' => <<<'PHP'
    public function __construct(\Illuminate\Database\Migrations\Migrator $migrator)
    {
        // [fishdub patch] $name perde para o $signature herdado do pai; prefixa como o MigrateCommand do pacote
        $this->signature = 'native:'.$this->signature;

        parent::__construct($migrator);
    }
PHP,
    ],
    'src/Commands/WipeDatabaseCommand.php' => [
        'search' => "    protected \$name = 'native:db:wipe';",
        'replace' => <<<'PHP'
    public function __construct()
    {
        // [fishdub patch] mesmo fix do MigrateCommand do pacote
        $this->signature = 'native:'.$this->signature;

        parent::__construct();
    }
PHP,
    ],
];

$base = __DIR__.'/../vendor/nativephp/desktop/';

foreach ($patches as $file => ['search' => $search, 'replace' => $replace]) {
    $path = $base.$file;

    if (! is_file($path)) {
        continue;
    }

    $content = file_get_contents($path);

    if (! str_contains($content, $search)) {
        echo "patch-nativephp: {$file} já corrigido (ou upstream atualizou) — pulado\n";

        continue;
    }

    file_put_contents($path, str_replace($search, $replace, $content));
    echo "patch-nativephp: {$file} corrigido\n";
}
