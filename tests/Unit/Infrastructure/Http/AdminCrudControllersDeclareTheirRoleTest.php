<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** EasyAdmin serves every CRUD under every dashboard: the role has to live on the class, not on the dashboard. */
final class AdminCrudControllersDeclareTheirRoleTest extends TestCase
{
    private const string NAMESPACE = 'App\\Infrastructure\\Http\\Controller\\Crud\\Admin\\';

    public function testEveryAdminCrudControllerCarriesIsGrantedOnTheClass(): void
    {
        $directory = \dirname(__DIR__, 4).'/src/Infrastructure/Http/Controller/Crud/Admin';
        $classesWithoutRole = [];
        $checked = 0;

        foreach ((new Finder())->files()->in($directory)->name('*CrudController.php') as $file) {
            $className = self::NAMESPACE.$file->getBasename('.php');
            self::assertTrue(class_exists($className), $className.' does not load.');
            ++$checked;

            if ((new \ReflectionClass($className))->getAttributes(IsGranted::class) === []) {
                $classesWithoutRole[] = $className;
            }
        }

        self::assertGreaterThanOrEqual(2, $checked);
        self::assertSame([], $classesWithoutRole, 'These CRUD controllers declare no #[IsGranted] on the class.');
    }
}
