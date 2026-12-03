<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/migrations/migration_lib.php';

/** The terms endpoints and contract edits, run as real controllers against migrated MySQL. */
final class DocumentTermsControllerTest extends TestCase
{
    private PDO $pdo;
    private array $users = [];
    private array $clients = [];
    private bool $hadGlobals = true;

    protected function setUp(): void
    {
        try {
            $this->pdo = migration_connection();
            $this->pdo->query('SELECT terms_snapshot FROM contracts LIMIT 0');
        } catch (Throwable) {
            self::markTestSkipped('Migrated MySQL is required for controller integration tests.');
        }
        $this->hadGlobals = (int)$this->pdo->query('SELECT COUNT(*) FROM terms_sets WHERE scope="global"')->fetchColumn() > 0;
        foreach (['admin', 'employee'] as $role) {
            $this->pdo->prepare('INSERT INTO users (username,email,password_hash,role,is_disabled) VALUES (?,?,?,?,1)')
                ->execute(['Synthetic terms ' . bin2hex(random_bytes(4)), bin2hex(random_bytes(8)) . '@example.invalid', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $role]);
            $this->users[$role] = (int)$this->pdo->lastInsertId();
        }
        // One client the plain user created (so may open), one created by someone else.
        foreach (['own' => $this->users['employee'], 'other' => $this->users['admin']] as $key => $creator) {
            $this->pdo->prepare("INSERT INTO clients (name,email,created_by) VALUES ('Synthetic terms client','never-send@example.invalid',?)")->execute([$creator]);
            $this->clients[$key] = (int)$this->pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) return;
        foreach ($this->clients as $id) {
            foreach (['invoice' => 'invoices', 'contract' => 'contracts'] as $type => $table) {
                $rows = $this->pdo->prepare("SELECT id FROM $table WHERE client_id=?");
                $rows->execute([$id]);
                foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $docId) {
                    $this->pdo->prepare('DELETE FROM document_revisions WHERE document_type=? AND document_id=?')->execute([$type, $docId]);
                }
                $this->pdo->prepare("DELETE FROM $table WHERE client_id=?")->execute([$id]);
            }
            $this->pdo->prepare('DELETE FROM jobs WHERE client_id=?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM activity_log WHERE client_id=?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM clients WHERE id=?')->execute([$id]);
        }
        foreach ($this->users as $id) $this->pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
        if (!$this->hadGlobals) $this->pdo->exec('DELETE FROM terms_sets WHERE scope="global"');
    }

    /** @return array{status:int,body:array} */
    private function call(string $controller, string $role, array $post = [], array $get = [], string $csrf = 'good-token'): array
    {
        $root = dirname(__DIR__, 2);
        $response = tempnam(sys_get_temp_dir(), 'pa-terms-response-');
        $script = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . 'session_start();$_SESSION=["csrf"=>"good-token","user"=>["id"=>' . $this->users[$role] . ',"role"=>' . var_export($role, true) . ']];'
            . '$_GET=' . var_export($get, true) . ';'
            . ($post ? '$_POST=' . var_export($post + ['csrf' => $csrf], true) . ';$_SERVER["REQUEST_METHOD"]="POST";' : '$_SERVER["REQUEST_METHOD"]="GET";')
            . 'require ' . var_export($root . '/src/config/db.php', true) . ';require ' . var_export($root . '/src/config/app.php', true) . ';'
            . 'require_once ' . var_export($root . '/src/utils/csrf.php', true) . ';require_once ' . var_export($root . '/src/utils/app_version.php', true) . ';'
            . '$appConfig["terms"]="Standard terms";$appConfig["email_provider"]="disabled";'
            . 'register_shutdown_function(static function(){file_put_contents(' . var_export($response, true) . ',(string)http_response_code());});'
            . 'require ' . var_export($root . '/src/controllers/' . $controller, true) . ';';
        try {
            $process = proc_open([PHP_BINARY, '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr);
            return ['status' => (int)file_get_contents($response), 'body' => json_decode((string)$stdout, true) ?? ['raw' => $stdout]];
        } finally {
            unlink($response);
        }
    }

    private function clientSet(int $clientId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT body FROM terms_sets WHERE scope="client" AND client_id=?');
        $stmt->execute([$clientId]);
        return ($body = $stmt->fetchColumn()) === false ? null : (string)$body;
    }

    public function testSavingClientTermsChecksTokenClientAccessAndPermission(): void
    {
        $save = ['scope' => 'client', 'client_id' => $this->clients['own'], 'body' => 'Client terms'];
        self::assertSame(400, $this->call('document/terms_save.php', 'admin', $save, [], 'forged')['status']);
        self::assertSame(403, $this->call('document/terms_save.php', 'employee', ['client_id' => $this->clients['other']] + $save)['status'], 'a client the user cannot open');
        self::assertSame(403, $this->call('document/terms_save.php', 'employee', $save)['status'], 'employees cannot edit clients');
        self::assertNull($this->clientSet($this->clients['own']));
        self::assertNull($this->clientSet($this->clients['other']));

        $saved = $this->call('document/terms_save.php', 'admin', $save);
        self::assertIsInt($saved['body']['id'] ?? null, json_encode($saved['body']));
        self::assertSame('Client terms', $this->clientSet($this->clients['own']));
        $global = $this->pdo->query('SELECT body FROM terms_sets WHERE scope="global" AND default_for="regular"')->fetchColumn();
        self::assertNotSame('Client terms', $global);
    }

    public function testOptionsNeverListAnotherClientsTerms(): void
    {
        $this->pdo->prepare('INSERT INTO terms_sets (name, body, scope, client_id) VALUES ("Other", "Private client terms", "client", ?)')->execute([$this->clients['other']]);
        $asUser = $this->call('document/terms_options.php', 'employee', [], ['client_id' => $this->clients['other'], 'kind' => 'regular']);
        self::assertNotContains('Private client terms', array_column($asUser['body']['options'], 'body'));
        $asAdmin = $this->call('document/terms_options.php', 'admin', [], ['client_id' => $this->clients['other'], 'kind' => 'regular']);
        self::assertSame('Private client terms', $asAdmin['body']['default_text']);
    }

    public function testOptionsUseTheSelectedProjectOnlyWhenTheClientMayUseIt(): void
    {
        $this->pdo->prepare("INSERT INTO projects (client_id, name, status) VALUES (?, 'Synthetic terms project', 'active')")->execute([$this->clients['own']]);
        $project = (int)$this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO project_meta (project_id, client_id, terms) VALUES (?,?,?)')->execute([$project, $this->clients['own'], 'Old job terms']);
        try {
            $get = ['client_id' => $this->clients['own'], 'kind' => 'regular', 'project_id' => $project];
            self::assertSame('Old job terms', $this->call('document/terms_options.php', 'admin', [], $get)['body']['default_text']);
            $get['client_id'] = $this->clients['other'];
            self::assertNotSame('Old job terms', $this->call('document/terms_options.php', 'admin', [], $get)['body']['default_text'], 'a project of another client is ignored');
        } finally {
            $this->pdo->prepare('DELETE FROM project_meta WHERE project_id=?')->execute([$project]);
            $this->pdo->prepare('DELETE FROM projects WHERE id=?')->execute([$project]);
        }
    }

    public function testEditingAContractKeepsItsTerms(): void
    {
        $post = ['client_id' => $this->clients['own'], 'billing_mode' => 'standard', 'discount_type' => 'none', 'discount_value' => '0', 'tax_percent' => '0',
            'deposit_type' => 'none', 'deposit_value' => '0', 'document_issuer_mode' => 'company',
            'item' => ['Mapping'], 'item_desc' => [''], 'item_qty' => ['1'], 'item_price' => ['100'], 'item_billing_unit' => ['each'], 'item_library_id' => [''],
            'item_key' => ['a'], 'item_parent_key' => [''], 'terms_set_id' => '', 'terms_text' => 'Agreed contract terms'];
        $this->call('contract/contracts_create.php', 'admin', $post);
        $stmt = $this->pdo->prepare('SELECT id, terms, terms_snapshot FROM contracts WHERE client_id=?');
        $stmt->execute([$this->clients['own']]);
        $contract = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['Agreed contract terms', 1], [$contract['terms'], (int)$contract['terms_snapshot']]);
        $invoice = $this->pdo->prepare('SELECT terms FROM invoices WHERE contract_id=?');
        $invoice->execute([$contract['id']]);
        self::assertSame('Agreed contract terms', $invoice->fetchColumn(), 'the first invoice carries the contract terms');

        $edit = $post;
        unset($edit['terms_set_id'], $edit['terms_text']);
        $this->call('contract/contracts_update.php', 'admin', ['id' => $contract['id']] + $edit);
        $stmt->execute([$this->clients['own']]);
        self::assertSame('Agreed contract terms', $stmt->fetch(PDO::FETCH_ASSOC)['terms'], 'a save without the Terms card keeps the terms');
    }

    public function testNewPageUsesAPreselectedProjectOnlyWhenTheUserMayUseIt(): void
    {
        $this->pdo->prepare("INSERT INTO projects (client_id, name, status) VALUES (?, 'Synthetic terms project', 'active')")->execute([$this->clients['other']]);
        $project = (int)$this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO project_meta (project_id, client_id, terms) VALUES (?,?,?)')->execute([$project, $this->clients['other'], 'Private job terms']);
        try {
            $page = fn (string $role): string => (string)$this->call('../views/pages/document/new.php', $role, [], ['as' => 'quote', 'project_id' => $project])['body']['raw'];
            self::assertStringContainsString('Private job terms', $page('admin'), 'an admin may start from any active project');
            $denied = $page('employee');
            self::assertStringNotContainsString('Private job terms', $denied, 'a project of another client brings no terms');
            self::assertStringNotContainsString('Synthetic terms project', $denied);
        } finally {
            $this->pdo->prepare('DELETE FROM project_meta WHERE project_id=?')->execute([$project]);
            $this->pdo->prepare('DELETE FROM projects WHERE id=?')->execute([$project]);
        }
    }
}
