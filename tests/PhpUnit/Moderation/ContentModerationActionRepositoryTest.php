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
  public function testIsHiddenByAdmin(bool $expected, ContentType $content_type, array $actions): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $content_id = 'audit '.uniqid();
    foreach ($actions as $action) {
      $audit = new ContentModerationAction();
      $audit->setContentType($content_type->value);
      $audit->setContentId($content_id);
      $audit->setAction($action);
      $em->persist($audit);
      $em->flush();
    }

    $repository = $em->getRepository(ContentModerationAction::class);
    $this->assertInstanceOf(ContentModerationActionRepository::class, $repository);

    $this->assertSame($expected, $repository->isHiddenByAdmin($content_type->value, $content_id));
  }

  /**
   * @return \Generator<string, array{bool, ContentType, list<string>}>
   */
  public static function provideActions(): \Generator
  {
    $auto_hidden = ContentModerationAction::ACTION_AUTO_HIDDEN;
    $warned = ContentModerationAction::ACTION_ADMIN_WARNED;
    $accepted = ContentModerationAction::ACTION_ADMIN_CONFIRMED;
    $hide_warned = ContentModerationAction::ACTION_ADMIN_HIDE_WARNED;
    $banned = ContentModerationAction::ACTION_ADMIN_BANNED;
    $reversed = ContentModerationAction::ACTION_ADMIN_REVERSED;
    $appeal_approved = ContentModerationAction::ACTION_APPEAL_APPROVED;
    $report_rejected = ContentModerationAction::ACTION_REPORT_REJECTED;

    yield 'project without a row' => [false, ContentType::Project, []];
    yield 'project hidden by the community' => [false, ContentType::Project, [$auto_hidden]];
    yield 'project warned, then hidden by the community' => [false, ContentType::Project, [$warned, $auto_hidden]];
    yield 'project report accepted' => [true, ContentType::Project, [$auto_hidden, $accepted]];
    yield 'project hidden with a warning' => [true, ContentType::Project, [$hide_warned]];
    yield 'project hidden by an admin, flagged by a late image scan' => [true, ContentType::Project, [$hide_warned, $auto_hidden]];
    yield 'project restored, then hidden by the community' => [false, ContentType::Project, [$accepted, $appeal_approved, $auto_hidden]];

    yield 'account hidden by the community' => [false, ContentType::User, [$auto_hidden]];
    yield 'account banned' => [true, ContentType::User, [$banned]];
    yield 'account hidden by the community, then banned' => [true, ContentType::User, [$auto_hidden, $banned]];
    yield 'account hidden by the community again after a lifted ban' => [false, ContentType::User, [$banned, $reversed, $auto_hidden]];
    yield 'account banned, later report rejected' => [true, ContentType::User, [$banned, $report_rejected]];
    yield 'account banned with raw SQL' => [true, ContentType::User, []];
    yield 'account banned again with raw SQL' => [true, ContentType::User, [$banned, $reversed]];
  }
}
