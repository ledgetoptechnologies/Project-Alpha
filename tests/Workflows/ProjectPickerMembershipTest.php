<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/utils/project_selection.php';

/** The New-document project picker lists projects the client (or its organization) is part of. */
final class ProjectPickerMembershipTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, organization_id INTEGER NULL)');
        $this->pdo->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY, client_id INTEGER, organization_id INTEGER NULL, status TEXT, archived_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE project_clients (project_id INTEGER, client_id INTEGER)');
        // 1 owns project 10; 2 is a contact on 20 (owned by org 7); 3 is in org 7; 4 is on nothing.
        $this->pdo->exec('INSERT INTO clients VALUES (1, NULL), (2, NULL), (3, 7), (4, NULL), (5, 8)');
        $this->pdo->exec("INSERT INTO projects VALUES (10, 1, NULL, 'active', NULL), (20, 9, 7, 'not_started', NULL), (30, 2, NULL, 'completed', NULL), (40, 5, 8, 'active', '2026-01-01')");
        $this->pdo->exec('INSERT INTO project_clients VALUES (20, 2), (40, 5)');
    }

    private function projectsFor(int $clientId): array
    {
        [$where, $params] = pa_active_project_filter_for_client($this->pdo, $clientId);
        $stmt = $this->pdo->prepare('SELECT p.id FROM projects p WHERE ' . implode(' AND ', $where) . ' ORDER BY p.id');
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testClientsSeeOnlyActiveProjectsTheyOrTheirOrganizationArePartOf(): void
    {
        self::assertSame([10], $this->projectsFor(1), 'owned project');
        self::assertSame([20], $this->projectsFor(2), 'contact on another organization\'s project; its completed own project is hidden');
        self::assertSame([20], $this->projectsFor(3), 'organization project');
        self::assertSame([], $this->projectsFor(4), 'no project: the picker stays hidden');
        self::assertSame([], $this->projectsFor(5), 'archived projects are hidden');
    }
}
