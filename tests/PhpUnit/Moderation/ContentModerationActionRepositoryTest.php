<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\DB\Entity\Moderation\ContentModerationAction;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\DB\Enum\ContentType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ContentModerationActionRepository::class)]
final class ContentModerationActionRepositoryTest extends KernelTestCase
{
  /**
   * @param list<string> $actions
   */
  #[DataProvider('provideActions')]
  public function testIsHiddenByAdmin(bool $expected, array $actions): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $content_id = 'audit '.uniqid();
    foreach ($actions as $action) {
      $audit = new ContentModerationAction();
      $audit->setContentType(ContentType::User->value);
      $audit->setContentId($content_id);
      $audit->setAction($action);
      $em->persist($audit);
      $em->flush();
    }

    $repository = $em->getRepository(ContentModerationAction::class);
    $this->assertInstanceOf(ContentModerationActionRepository::class, $repository);

    $this->assertSame($expected, $repository->isHiddenByAdmin(ContentType::User->value, $content_id));
    $this->assertFalse($repository->isHiddenByAdmin(ContentType::Project->value, $content_id), 'another type with the same id');
  }

  /**
   * @return \Generator<string, array{bool, list<string>}>
   */
  public static function provideActions(): \Generator
  {
    yield 'never moderated' => [false, []];
    yield 'hidden by the community only' => [false, [ContentModerationAction::ACTION_AUTO_HIDDEN]];
    yield 'warned, then hidden by the community' => [false, [ContentModerationAction::ACTION_ADMIN_WARNED, ContentModerationAction::ACTION_AUTO_HIDDEN]];
    yield 'report accepted' => [true, [ContentModerationAction::ACTION_AUTO_HIDDEN, ContentModerationAction::ACTION_ADMIN_CONFIRMED]];
    yield 'hidden with a warning' => [true, [ContentModerationAction::ACTION_ADMIN_HIDE_WARNED]];
    yield 'banned' => [true, [ContentModerationAction::ACTION_ADMIN_BANNED]];
    yield 'banned, later report rejected' => [true, [ContentModerationAction::ACTION_ADMIN_BANNED, ContentModerationAction::ACTION_REPORT_REJECTED]];
    yield 'ban reversed' => [false, [ContentModerationAction::ACTION_ADMIN_BANNED, ContentModerationAction::ACTION_ADMIN_REVERSED]];
    yield 'appeal approved' => [false, [ContentModerationAction::ACTION_ADMIN_CONFIRMED, ContentModerationAction::ACTION_APPEAL_APPROVED]];
    yield 'appeal approved, then banned again' => [true, [ContentModerationAction::ACTION_ADMIN_BANNED, ContentModerationAction::ACTION_APPEAL_APPROVED, ContentModerationAction::ACTION_ADMIN_BANNED]];
  }
}
