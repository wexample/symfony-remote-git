<?php

declare(strict_types=1);

namespace Wexample\SymfonyRemoteGit\Tests\Unit;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Wexample\PhpRemoteGit\Class\GitRepository;
use Wexample\SymfonyRemoteGit\Entity\RemoteGitRepository;
use Wexample\SymfonyRemoteGit\EventSubscriber\RemoteGitRefreshSubscriber;
use Wexample\SymfonyRemoteGit\Repository\RemoteGitRepositoryRepository;
use Wexample\SymfonyRemoteGit\Service\RemoteGitRefreshService;
use Wexample\SymfonyRemoteGit\Tests\Fixtures\AppNote;
use Wexample\SymfonyRemoteGit\Tests\Fixtures\FakeGitHostClient;

/**
 * The passes are run on an entity manager and a table as an application has
 * them, in memory: what a pass keeps is read back from the table.
 */
final class RemoteGitRefreshServiceTest extends TestCase
{
    private EntityManager $entityManager;

    private RemoteGitRepositoryRepository $repositories;

    private ArrayAdapter $cache;

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        if (! Type::hasType(UuidType::NAME)) {
            Type::addType(UuidType::NAME, UuidType::class);
        }

        $config = ORMSetup::createAttributeMetadataConfig([], true);
        $config->enableNativeLazyObjects(true);
        // The columns as an application names them, and as the table's unique key does.
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $this->entityManager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        (new SchemaTool($this->entityManager))->createSchema([
            $this->entityManager->getClassMetadata(RemoteGitRepository::class),
            $this->entityManager->getClassMetadata(AppNote::class),
        ]);

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $this->repositories = new RemoteGitRepositoryRepository($registry);
        $this->cache = new ArrayAdapter();
    }

    /**
     * @param array<string, FakeGitHostClient> $clients by account key, in the configuration's order
     */
    private function service(array $clients): RemoteGitRefreshService
    {
        $warnings = &$this->warnings;
        $logger = new class ($warnings) extends AbstractLogger {
            public function __construct(private array &$warnings)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->warnings[] = (string) $message;
            }
        };

        return new RemoteGitRefreshService(
            $this->repositories,
            $this->entityManager,
            $this->cache,
            $logger,
            24,
            array_map(static fn (FakeGitHostClient $client): array => ['owner' => 'acme', 'client' => $client], $clients),
        );
    }

    private function repository(string $id, string $name): GitRepository
    {
        return new GitRepository($id, $name, 'https://git.test/'.$id);
    }

    /**
     * What the table holds, read again: not what a pass left in memory.
     *
     * @return array<string, RemoteGitRepository> by account and name
     */
    private function rows(): array
    {
        $this->entityManager->clear();
        $rows = [];

        foreach ($this->repositories->findAll() as $row) {
            $rows[$row->getAccount().'/'.$row->getName()] = $row;
        }

        ksort($rows);

        return $rows;
    }

    public function testAnAccountIsListedThenEachRepositoryRead(): void
    {
        $github = new FakeGitHostClient(
            [$this->repository('acme/api', 'api'), $this->repository('acme/web', 'web')],
            ['acme/api' => ['2026-11-13' => 4]]
        );

        $this->assertSame(2, $this->service(['github' => $github])->refresh());

        $rows = $this->rows();
        $this->assertSame(['github/api', 'github/web'], array_keys($rows));
        $this->assertSame(['2026-11-13' => 4], $rows['github/api']->getCommits());
        $this->assertNotNull($rows['github/web']->getRefreshedAt());
    }

    public function testAListIsReadOncePerWindowAndARepositoryOnceFresh(): void
    {
        $github = new FakeGitHostClient([$this->repository('acme/api', 'api')]);

        $this->service(['github' => $github])->refresh();
        $this->assertSame(0, $this->service(['github' => $github])->refresh());

        $this->assertSame(1, $github->listed);
        $this->assertSame(['acme/api'], $github->read);
    }

    public function testTheLimitBoundsAPass(): void
    {
        $github = new FakeGitHostClient([$this->repository('acme/a', 'a'), $this->repository('acme/b', 'b'), $this->repository('acme/c', 'c')]);
        $service = $this->service(['github' => $github]);

        $this->assertSame(2, $service->refresh(2));
        $this->assertSame(1, $service->refresh(2));
        $this->assertSame(['acme/a', 'acme/b', 'acme/c'], $github->read);
    }

    public function testAMirrorIsListedButCountedFromTheFirstAccount(): void
    {
        $github = new FakeGitHostClient([$this->repository('acme/api', 'api')]);
        $gitlab = new FakeGitHostClient([$this->repository('42', 'api'), $this->repository('43', 'tools')]);

        $this->service(['github' => $github, 'gitlab' => $gitlab])->refresh();

        $this->assertSame(['github/api', 'gitlab/api', 'gitlab/tools'], array_keys($this->rows()));
        $this->assertSame(['acme/api'], $github->read);
        $this->assertSame(['43'], $gitlab->read);
    }

    public function testARepositoryGoneFromTheHostIsNoLongerCountedAndARenamedOneFollowed(): void
    {
        $github = new FakeGitHostClient([$this->repository('acme/api', 'api'), $this->repository('acme/old', 'old')]);
        $this->service(['github' => $github])->refresh();

        $github->repositories = [$this->repository('acme/api', 'api-v2')];
        $this->cache->clear();
        $this->service(['github' => $github])->refresh();

        $this->assertSame(['github/api-v2'], array_keys($this->rows()));
    }

    public function testCommitsTheHostIsStillCountingAreAskedAgainLater(): void
    {
        $github = new FakeGitHostClient([$this->repository('acme/api', 'api')], ['acme/api' => null]);

        $this->assertSame(0, $this->service(['github' => $github])->refresh());
        $this->assertNull($this->rows()['github/api']->getRefreshedAt());

        $github->commits = ['acme/api' => ['2026-11-13' => 1]];
        $this->assertSame(1, $this->service(['github' => $github])->refresh());
    }

    public function testAFailingHostLeavesWhatWasReadAndIsTriedAgain(): void
    {
        $github = new FakeGitHostClient([$this->repository('acme/api', 'api')], ['acme/api' => ['2026-11-13' => 4]]);
        $this->service(['github' => $github])->refresh();
        $this->cache->clear();
        $this->rows()['github/api']->setCommits(['2026-11-13' => 4], new DateTimeImmutable('-2 days'));
        $this->entityManager->flush();

        $github->failing = true;
        $this->assertSame(0, $this->service(['github' => $github])->refresh());

        $this->assertSame(['2026-11-13' => 4], $this->rows()['github/api']->getCommits());
        $this->assertCount(2, $this->warnings);

        // Not marked as listed: the next pass asks the host again.
        $this->service(['github' => $github])->refresh();
        $this->assertSame(3, $github->listed);
    }

    public function testWhatARequestLeftUnsavedIsNotWrittenByThePassThatFollowsItsResponse(): void
    {
        $note = new AppNote('Kept');
        $this->entityManager->persist($note);
        $this->entityManager->flush();

        // The request: a value it refused, set on the entity and never flushed.
        $note->title = 'Refused';

        $github = new FakeGitHostClient([$this->repository('acme/api', 'api')], ['acme/api' => ['2026-11-13' => 4]]);
        (new RemoteGitRefreshSubscriber($this->service(['github' => $github]), new ArrayAdapter(), true, 3))->onTerminate(
            new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response())
        );

        $this->assertSame('Kept', $this->entityManager->getConnection()->fetchOne('SELECT title FROM app_note'));
        // Nor taken from the manager: still the request's to save or to drop.
        $this->assertTrue($this->entityManager->contains($note));
        $this->assertSame('Refused', $note->title);
        // What the pass read is kept all the same.
        $this->assertSame(['2026-11-13' => 4], $this->rows()['github/api']->getCommits());
    }
}
