<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/migrations/migration_lib.php';
require_once dirname(__DIR__, 2) . '/src/utils/acl_middleware.php';

use PHPUnit\Framework\TestCase;

/**
 * The financial Home page is only for admins and staff with financial.view.
 * Everyone else gets their own dashboard, and the ACL still runs (Hub 286b70bd).
 */
final class HomeDashboardAccessTest extends TestCase
{
    private PDO $pdo;
    private array $userIds = [];
    private array $session = [];

    protected function setUp(): void
    {
        try {
            $this->pdo = migration_connection();
        } catch (Throwable $error) {
            $this->markTestSkipped('MySQL backend unavailable: ' . $error->getMessage());
        }
        $this->session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
        if (!isset($this->pdo)) return;
        foreach ($this->userIds as $userId) {
            $this->pdo->prepare('DELETE FROM user_permissions_overrides WHERE user_id = ?')->execute([$userId]);
            $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        }
    }

    public function testStaffWithoutFinancialViewGetTheirOwnDashboard(): void
    {
        $this->signIn($this->insertUser('member'), 'member');
        self::assertSame('user-dashboard', acl_home_page($this->pdo, 'home'));

        // The page they are sent to passes the ACL without exiting.
        acl_middleware($this->pdo, 'user-dashboard');
        self::assertTrue(true);
    }

    public function testRolesFollowFinancialViewIncludingAnExplicitDeny(): void
    {
        $this->signIn($this->insertUser('staff'), 'staff');
        self::assertSame('user-dashboard', acl_home_page($this->pdo, 'home'));

        $owner = $this->insertUser('owner');
        $this->signIn($owner, 'owner');
        self::assertSame('home', acl_home_page($this->pdo, 'home'));

        $deniedOwner = $this->insertUser('owner');
        $this->pdo->prepare('INSERT INTO user_permissions_overrides (user_id, organization_id, permission, allowed) VALUES (?, NULL, "financial.view", 0)')->execute([$deniedOwner]);
        $this->signIn($deniedOwner, 'owner');
        self::assertSame('user-dashboard', acl_home_page($this->pdo, 'home'));
    }

    public function testPagesWithoutAViewNeverFallBackToHome(): void
    {
        $root = dirname(__DIR__, 2);
        $index = (string)file_get_contents($root . '/public/index.php');
        self::assertStringNotContainsString("return \$base . 'home.php';", $index);
        self::assertStringContainsString("return \$base . 'not-found.php';", $index);
        $view = (string)file_get_contents($root . '/src/views/pages/not-found.php');
        self::assertStringNotContainsString('home.php', $view);
        self::assertStringContainsString('http_response_code(404)', $view);
    }

    public function testFinancialViewOrAdminKeepsHome(): void
    {
        $staff = $this->insertUser('member');
        $this->pdo->prepare('INSERT INTO user_permissions_overrides (user_id, organization_id, permission, allowed) VALUES (?, NULL, "financial.view", 1)')->execute([$staff]);
        $this->signIn($staff, 'member');
        self::assertSame('home', acl_home_page($this->pdo, 'home'));

        $this->signIn($this->insertUser('admin'), 'admin');
        self::assertSame('home', acl_home_page($this->pdo, 'home'));
    }

    public function testOtherPagesAndSignedOutRequestsAreUntouched(): void
    {
        $this->signIn($this->insertUser('member'), 'member');
        self::assertSame('clients', acl_home_page($this->pdo, 'clients'));
        $_SESSION = [];
        self::assertSame('home', acl_home_page($this->pdo, 'home'));
    }

    public function testFrontControllerUsesTheCheckAndFailsClosed(): void
    {
        $index = (string)file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        self::assertStringNotContainsString('get_active_org_id', $index);
        self::assertMatchesRegularExpression('/\$page = acl_home_page\(\$pdo, \$page\);\s*acl_middleware\(\$pdo, \$page\);/', $index);
        self::assertMatchesRegularExpression("/\[acl\] middleware failed.*?http_response_code\(503\);.*?exit;/s", $index);
    }

    private function signIn(int $userId, string $role): void
    {
        $_SESSION = ['user' => ['id' => $userId, 'role' => $role]];
    }

    private function insertUser(string $role): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO users (email, username, password_hash, role) VALUES (?, ?, ?, ?)');
        $stmt->execute([bin2hex(random_bytes(6)) . '@example.invalid', 'Home ACL ' . $role, password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT), $role]);
        return $this->userIds[] = (int)$this->pdo->lastInsertId();
    }
}
