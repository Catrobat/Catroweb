<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Studio;

use App\Api\Services\Studio\StudioApiProcessor;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioProject;
use App\DB\Entity\User\User;
use App\Moderation\AutoModerationService;
use App\Moderation\TextSanitizer;
use App\Project\ProjectManager;
use App\Studio\StudioManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(StudioApiProcessor::class)]
final class StudioApiProcessorRemoveProjectTest extends TestCase
{
  #[Group('unit')]
  #[DataProvider('provideCases')]
  public function testRemoveProject(string $caller, bool $is_member, bool $is_admin, bool $in_studio, string $expected): void
  {
    $owner = new User();
    $owner->setId('owner');
    $stranger = new User();
    $stranger->setId('stranger');
    $project = new Project();
    $project->setUser($owner);

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('find')->willReturn($project);

    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->method('isUserInStudio')->willReturn($is_member);
    $studio_manager->method('isUserAStudioAdmin')->willReturn($is_admin);
    $studio_manager->method('findStudioProject')->willReturn($in_studio ? new StudioProject() : null);
    $studio_manager->expects('ok' === $expected ? $this->once() : $this->never())->method('deleteProjectFromStudio');

    $processor = new StudioApiProcessor(
      $studio_manager,
      $project_manager,
      $this->createStub(TextSanitizer::class),
      $this->createStub(AutoModerationService::class),
    );

    $this->assertSame($expected, $processor->removeProject('owner' === $caller ? $owner : $stranger, new Studio(), 'project-id'));
  }

  /**
   * @return array<string, array{string, bool, bool, bool, string}>
   */
  public static function provideCases(): array
  {
    // caller, is member, is studio admin, project in studio => result
    return [
      'owner, not a member' => ['owner', false, false, true, 'ok'],
      'owner, not a member, project not in studio' => ['owner', false, false, false, 'not_found'],
      'stranger, not a member' => ['stranger', false, false, true, 'forbidden'],
      'stranger, not a member, project not in studio' => ['stranger', false, false, false, 'forbidden'],
      'member, not the owner' => ['stranger', true, false, true, 'forbidden'],
      'member, project not in studio' => ['stranger', true, false, false, 'not_found'],
      'studio admin' => ['stranger', true, true, true, 'ok'],
    ];
  }

  #[Group('unit')]
  public function testUnknownProjectIsForbiddenForNonMembers(): void
  {
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('find')->willReturn(null);
    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('isUserInStudio')->willReturn(false);

    $processor = new StudioApiProcessor(
      $studio_manager,
      $project_manager,
      $this->createStub(TextSanitizer::class),
      $this->createStub(AutoModerationService::class),
    );

    $user = new User();
    $user->setId('stranger');
    $this->assertSame('forbidden', $processor->removeProject($user, new Studio(), 'missing'));
  }
}
