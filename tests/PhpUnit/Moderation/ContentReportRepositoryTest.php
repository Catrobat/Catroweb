<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\DB\Entity\Moderation\ContentModerationAction;
use App\DB\Entity\Moderation\ContentReport;
use App\DB\EntityRepository\Moderation\ContentReportRepository;
use App\DB\Enum\ContentType;
use App\DB\Enum\ReportCategory;
use App\DB\Enum\ReportState;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(ContentReportRepository::class)]
final class ContentReportRepositoryTest extends KernelTestCase
{
  /**
   * @param list<array{int, ReportState}> $reports minutes ago and state
   * @param list<int>                     $alerts  minutes ago
   */
  #[DataProvider('provideBrigadingHistories')]
  public function testHasBrigadingAlertForPendingReports(bool $expected, array $reports, array $alerts): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $connection = $em->getConnection();
    $connection->beginTransaction();

    try {
      $content_id = 'brigaded '.uniqid();
      $now = new \DateTime();

      foreach ($reports as [$minutes_ago, $state]) {
        $report = new ContentReport();
        $report->setContentType(ContentType::Project->value);
        $report->setContentId($content_id);
        $report->setCategory(ReportCategory::Spam->value);
        $report->setState($state->value);
        $report->setCreatedAt((clone $now)->modify("-{$minutes_ago} minutes"));
        $em->persist($report);
      }

      foreach ($alerts as $minutes_ago) {
        $alert = new ContentModerationAction();
        $alert->setContentType(ContentType::Project->value);
        $alert->setContentId($content_id);
        $alert->setAction(ContentModerationAction::ACTION_BRIGADING_SUSPECTED);
        $alert->setCreatedAt((clone $now)->modify("-{$minutes_ago} minutes"));
        $em->persist($alert);
      }

      $em->flush();
      $repository = $em->getRepository(ContentReport::class);
      $this->assertInstanceOf(ContentReportRepository::class, $repository);

      $this->assertSame($expected, $repository->hasBrigadingAlertForPendingReports(ContentType::Project->value, $content_id));
    } finally {
      $connection->rollBack();
      $em->clear();
    }
  }

  /**
   * @return \Generator<string, array{bool, list<array{int, ReportState}>, list<int>}>
   */
  public static function provideBrigadingHistories(): \Generator
  {
    yield 'never alerted' => [false, [[10, ReportState::New]], []];
    yield 'alerted since the oldest pending report' => [true, [[10, ReportState::New], [1, ReportState::New]], [5]];
    yield 'alerted in the same second' => [true, [[5, ReportState::New]], [5]];
    yield 'alerted about reports resolved since' => [false, [[60, ReportState::Rejected], [1, ReportState::New]], [30]];
  }
}
