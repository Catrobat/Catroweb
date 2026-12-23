<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\Entity\Docs;

use App\DB\Entity\Docs\DocEmbedding;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(DocEmbedding::class)]
#[Group('unit')]
final class DocEmbeddingTest extends TestCase
{
  public function testGettersReturnConstructorValues(): void
  {
    $embedding = new DocEmbedding('hash_abc123', [0.25, -0.5, 0.75]);

    self::assertSame('hash_abc123', $embedding->getTextHash());
    self::assertSame([0.25, -0.5, 0.75], $embedding->getVector());
  }

  #[DataProvider('mariaDbVersionsProvider')]
  public function testVectorColumnIsQuotedInMappingDdlDqlAndMatchesUnquotedPhysicalColumn(string $server_version): void
  {
    $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 5).'/src/DB/Entity/Docs'], true);
    $config->enableNativeLazyObjects(true);
    $connection = DriverManager::getConnection([
      'driver' => 'pdo_mysql',
      'serverVersion' => $server_version,
    ]);
    $em = new EntityManager($connection, $config);
    $metadata = $em->getClassMetadata(DocEmbedding::class);

    self::assertTrue($metadata->fieldMappings['vector']->quoted);
    self::assertSame('vector', $metadata->getColumnName('vector'));

    $schema_tool = new SchemaTool($em);
    $create_sql = $schema_tool->getCreateSchemaSql([$metadata]);
    self::assertCount(1, $create_sql);
    self::assertStringContainsString('`vector` JSON NOT NULL', $create_sql[0]);

    $dql_sql = $em->createQuery(
      'SELECT e.text_hash, e.vector FROM '.DocEmbedding::class.' e WHERE e.text_hash = :hash'
    )->getSQL();
    self::assertIsString($dql_sql);
    self::assertStringContainsString('.`vector`', $dql_sql);

    // Physical column name remains `vector` (no migration needed on already-migrated databases).
    $existing_schema = Schema::editor()
      ->setTables(
        Table::editor()
          ->setUnquotedName('doc_embedding')
          ->setColumns(
            Column::editor()
              ->setUnquotedName('text_hash')
              ->setTypeName(Types::STRING)
              ->setLength(32)
              ->create(),
            Column::editor()
              ->setUnquotedName('vector')
              ->setTypeName(Types::JSON)
              ->create()
          )
          ->setPrimaryKeyConstraint(
            PrimaryKeyConstraint::editor()
              ->setUnquotedColumnNames('text_hash')
              ->create()
          )
          ->create()
      )
      ->create()
    ;

    $platform = $connection->getDatabasePlatform();
    $diff = (new Comparator($platform))->compareSchemas(
      $existing_schema,
      $schema_tool->getSchemaFromMetadata([$metadata])
    );

    self::assertSame([], $platform->getAlterSchemaSQL($diff));
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function mariaDbVersionsProvider(): iterable
  {
    yield 'MariaDB 10.11' => ['10.11.7-MariaDB'];
    yield 'MariaDB 11.8' => ['11.8.2-MariaDB'];
    yield 'MariaDB 13.1' => ['13.1.2-MariaDB'];
  }
}
