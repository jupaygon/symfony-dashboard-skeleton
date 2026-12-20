<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security;

use App\Domain\Model\Organization;
use App\Domain\Model\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Runs against the test database (`<database>_test`), rebuilt from the mapping before each test. */
final class PanelAccessTest extends KernelTestCase
{
    private const string PASSWORD = 'Correct-Horse-Battery-Staple-42';

    private EntityManagerInterface $entityManager;

    private Organization $organization;

    /** @var array<string, string> */
    private array $cookies = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $rateLimiterCache = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();

        $this->organization = new Organization();
        $this->organization->setName('Acme Corp');
        $this->entityManager->persist($this->organization);
    }

    public function testAnAdminImpersonatesAUserOfTheirOrganization(): void
    {
        $this->persistUser('admin@example.test', [User::ROLE_ADMIN]);
        $this->persistUser('ana@example.test', []);
        $this->signIn('admin@example.test');

        $switched = $this->request('GET', '/dashboard?_switch_user=ana@example.test');

        self::assertSame(Response::HTTP_FOUND, $switched->getStatusCode());
        self::assertSame(Response::HTTP_FORBIDDEN, $this->request('GET', '/admin')->getStatusCode());
        self::assertSame(Response::HTTP_FOUND, $this->request('GET', '/admin?_switch_user=_exit')->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->request('GET', '/admin')->getStatusCode());
    }

    public function testAnAdminCannotImpersonateASuperAdmin(): void
    {
        $this->persistUser('admin@example.test', [User::ROLE_ADMIN]);
        $this->persistUser('root@example.test', [User::ROLE_SUPER_ADMIN]);
        $this->signIn('admin@example.test');

        self::assertSame(Response::HTTP_FORBIDDEN, $this->request('GET', '/admin?_switch_user=root@example.test')->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->request('GET', '/admin')->getStatusCode());
    }

    public function testAnAdminCannotImpersonateAnotherAdmin(): void
    {
        $this->persistUser('admin@example.test', [User::ROLE_ADMIN]);
        $this->persistUser('other-admin@example.test', [User::ROLE_ADMIN]);
        $this->signIn('admin@example.test');

        self::assertSame(Response::HTTP_FORBIDDEN, $this->request('GET', '/admin?_switch_user=other-admin@example.test')->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function adminCrudIndexes(): iterable
    {
        foreach (['admin', 'dashboard'] as $dashboard) {
            foreach (['user', 'organization'] as $crud) {
                yield \sprintf('/%s/%s', $dashboard, $crud) => [\sprintf('/%s/%s', $dashboard, $crud)];
            }
        }
    }

    #[DataProvider('adminCrudIndexes')]
    public function testAUserGets403OnTheUsersAndOrganizationsCrudThroughAnyDashboard(string $path): void
    {
        $this->persistUser('ana@example.test', []);
        $this->signIn('ana@example.test');

        self::assertSame(Response::HTTP_FORBIDDEN, $this->request('GET', $path)->getStatusCode());
    }

    #[DataProvider('adminCrudIndexes')]
    public function testAnAdminOpensTheUsersAndOrganizationsCrud(string $path): void
    {
        $this->persistUser('admin@example.test', [User::ROLE_ADMIN]);
        $this->signIn('admin@example.test');

        self::assertSame(Response::HTTP_OK, $this->request('GET', $path)->getStatusCode());
    }

    private function signIn(string $email): void
    {
        $form = (string) $this->request('GET', '/login')->getContent();
        if (preg_match('/name="_csrf_token" value="([^"]+)"/', $form, $matches) !== 1) {
            self::fail('The login form carries no CSRF token.');
        }

        $response = $this->request('POST', '/login', [
            '_username' => $email,
            '_password' => self::PASSWORD,
            '_csrf_token' => html_entity_decode($matches[1]),
        ]);
        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertStringNotContainsString('/login', (string) $response->headers->get('Location'));
    }

    /** @param array<string, string> $parameters */
    private function request(string $method, string $path, array $parameters = []): Response
    {
        $kernel = self::$kernel ?? throw new \LogicException('The kernel is booted in setUp().');
        // The login token is stateless: Symfony accepts it from a same-origin request.
        $response = $kernel->handle(Request::create($path, $method, $parameters, $this->cookies, [], ['HTTP_ORIGIN' => 'http://localhost']));
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }

    /** @param list<string> $roles */
    private function persistUser(string $email, array $roles): void
    {
        $userPasswordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $userPasswordHasher);

        $user = new User();
        $user->setEmail($email);
        $user->setName($email);
        $user->setRoles($roles);
        $user->setPassword($userPasswordHasher->hashPassword($user, self::PASSWORD));
        $user->addOrganization($this->organization);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }
}
