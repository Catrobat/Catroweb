<?php

declare(strict_types=1);

namespace App\System\Testing\Behat\Context;

use App\DB\Entity\MediaLibrary\MediaAsset;
use App\DB\Entity\MediaLibrary\MediaCategory;
use App\DB\Entity\MediaLibrary\MediaFileType;
use App\DB\Entity\Moderation\ContentAppeal;
use App\DB\Entity\Moderation\ContentReport;
use App\DB\Entity\Project\Extension;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectCodeStatistics;
use App\DB\Entity\Project\ProjectDownloads;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\Project\Scratch\ScratchProject;
use App\DB\Entity\Project\Tag;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioActivity;
use App\DB\Entity\Studio\StudioInvite;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\System\MaintenanceInformation;
use App\DB\Entity\System\Statistic;
use App\DB\Entity\System\Survey;
use App\DB\Entity\Translation\ProjectCustomTranslation;
use App\DB\Entity\Translation\ProjectMachineTranslation;
use App\DB\Entity\User\Achievements\Achievement;
use App\DB\Entity\User\Achievements\UserAchievement;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\BroadcastNotification;
use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\Notifications\CommentNotification;
use App\DB\Entity\User\Notifications\FollowNotification;
use App\DB\Entity\User\Notifications\LikeNotification;
use App\DB\Entity\User\Notifications\ModerationNotification;
use App\DB\Entity\User\Notifications\NewProjectNotification;
use App\DB\Entity\User\Notifications\RemixNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use App\DB\Enum\AppealState;
use App\DB\Enum\ReportState;
use App\DB\Generator\MyUuidGenerator;
use App\Docs\DocsSync;
use App\Docs\Search\DocsSearchIndexer;
use App\Moderation\ReportProcessor;
use App\Project\CodeStatistics\CodeStatisticsParser;
use App\Storage\FileHelper;
use App\Storage\ScreenshotRepository;
use App\System\Commands\DBUpdater\UpdateAchievementsCommand;
use App\System\Commands\Helpers\CommandHelper;
use App\System\Testing\Behat\ContextTrait;
use App\System\Testing\FakeScratchFetcher;
use App\Utils\TimeUtils;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\Exception\ORMException;
use FOS\ElasticaBundle\Index\IndexManager;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Process\Process;

class DataFixturesContext implements Context
{
  use ContextTrait;

  #[\Behat\Step\Given('user :username has refresh sessions :tokens')]
  public function userHasRefreshSessions(string $username, string $tokens): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertInstanceOf(User::class, $user);
    foreach (explode(',', $tokens) as $token) {
      $this->getManager()->persist(\App\DB\Entity\RefreshToken::createForUserWithTtl(trim($token), $user, 3600));
    }
    $this->getManager()->flush();
  }

  #[\Behat\Step\Then('user :username should have :count refresh sessions')]
  public function userShouldHaveRefreshSessions(string $username, string $count): void
  {
    Assert::assertSame((int) $count, $this->getManager()->getRepository(\App\DB\Entity\RefreshToken::class)->count(['username' => $username]));
  }

  #[\Behat\Step\Then('refresh session :token should be revoked')]
  public function refreshSessionShouldBeRevoked(string $token): void
  {
    Assert::assertNull($this->getManager()->getRepository(\App\DB\Entity\RefreshToken::class)->findOneBy(['refreshToken' => $token]));
  }

  private array $projects = [];

  private array $featured_projects = [];

  private array $media_files = [];

  private array $users = [];

  #[\Behat\Hook\BeforeFeature]
  public static function resetElastic(): void
  {
    $process = new Process(['bin/console', 'fos:elastica:reset', '-q']);
    $process->run();
  }

  #[\Behat\Step\Given('the docs are synced from the test docs folder')]
  public function theDocsAreSyncedFromTheTestDocsRepo(): void
  {
    $sync = $this->getSymfonyService(DocsSync::class);
    Assert::assertInstanceOf(DocsSync::class, $sync);
    $sync->import(DocsSync::readDirectory($sync->docs_dir), DocsSync::readMedia($sync->docs_dir)); // tests/TestData/Docs in the test environment
  }

  /**
   * Indexes the synced docs for the docs search (the fake embedder gives them vectors).
   */
  #[\Behat\Step\Given('the docs search index is up-to-date')]
  public function theDocsSearchIndexIsUpToDate(): void
  {
    $indexer = $this->getSymfonyService(DocsSearchIndexer::class);
    Assert::assertInstanceOf(DocsSearchIndexer::class, $indexer);
    $indexer->rebuild();
  }

  #[\Behat\Step\Given('the next Uuid Value will be :id')]
  public function theNextUuidValueWillBe(string $id): void
  {
    MyUuidGenerator::setNextValue($id);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^the current time is "([^"]*)"$/')]
  public function theCurrentTimeIs(string $time): void
  {
    $date = new \DateTime($time, new \DateTimeZone('UTC'));
    TimeUtils::freezeTime($date);
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Users
  // -------------------------------------------------------------------------------------------------------------------
  #[\Behat\Step\Given('/^there are users:$/')]
  public function thereAreUsers(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $user = $this->insertUser($config, false);
      $this->users[] = $user;
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are followers:$/')]
  public function thereAreFollowers(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      /** @var User|null $user */
      $user = $this->getUserManager()->findOneBy(['username' => $config['name']]);

      $followings = explode(', ', (string) $config['following']);
      foreach ($followings as $follow) {
        /** @var User|null $follow_user */
        $follow_user = $this->getUserManager()->findOneBy(['username' => $follow]);
        $user->addFollowing($follow_user);
        $this->getUserManager()->updateUser($user);
      }
    }

    $users = $this->users;
    unset($this->users);

    /** @var User|null $user */
    foreach ($users as $user) {
      $this->users[] = $this->getUserManager()->find($user->getId());
    }
  }

  #[\Behat\Step\Given('/^there are admins:$/')]
  public function thereAreAdmins(TableNode $table): void
  {
    foreach ($table->getHash() as $user_config) {
      $user_config['admin'] = 'true';
      $this->insertUser($user_config, false);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are (\d+) additional users$/')]
  #[\Behat\Step\Given('/^there are (\d+) users$/')]
  public function thereAreManyUsers(string $user_count): void
  {
    $list = ['name'];
    $base = 10 ** strlen(strval((int) $user_count - 1));
    for ($i = 0; $i < $user_count; ++$i) {
      $list[] = 'User'.($base + $i);
    }

    $table = TableNode::fromList($list);
    $this->thereAreUsers($table);
  }

  #[\Behat\Step\Then('/^the following users exist in the database:$/')]
  public function theFollowingUsersExistInTheDatabase(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->assertUser($config);
    }
  }

  #[\Behat\Step\Then('/^the user "([^"]*)" should not exist$/')]
  public function theUserShouldNotExist(string $username): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertNull($user);
  }

  #[\Behat\Step\Then('/^the user "([^"]*)" with email "([^"]*)" should exist and be enabled$/')]
  public function theUserWithUsernameAndEmailShouldExistAndBeEnabled(string $username, string $email): void
  {
    $em = $this->getManager();
    $user = $em->getRepository(User::class)->findOneBy([
      'username' => $username,
    ]);

    Assert::assertInstanceOf(User::class, $user);
    Assert::assertEquals($email, $user->getEmail());
    Assert::assertTrue($user->IsEnabled());
  }

  #[\Behat\Step\Given(':number_of_users users follow:')]
  public function thereAreNUsersThatFollow(string $number_of_users, TableNode $table): void
  {
    $user = $table->getHash()[0];
    $followedUser = $this->insertUser($user, false);
    for ($i = 1; $i < $number_of_users; ++$i) {
      $user = $this->insertUser([], false);
      $user->addFollowing($followedUser);
      $this->getUserManager()->updateUser($user, false);
      $notification = new FollowNotification($followedUser, $user);
      $this->getManager()->persist($notification);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\When('/^User "([^"]*)" is followed by "([^"]*)"$/')]
  public function userIsFollowed(string $user_id, string $follow_ids_as_string): void
  {
    /** @var User|null $user */
    $user = $this->getUserManager()->find($user_id);

    $ids = explode(',', $follow_ids_as_string);
    foreach ($ids as $id) {
      /** @var User|null $followUser */
      $followUser = $this->getUserManager()->find($id);
      $user->addFollowing($followUser);
      $this->getUserManager()->updateUser($user);
    }
  }

  #[\Behat\Step\When('/^User "([^"]*)" is followed by user "([^"]*)"$/')]
  public function userIsFollowedByUser(string $user_id, string $follow_id): void
  {
    /** @var User|null $user */
    $user = $this->getUserManager()->find($user_id);

    /** @var User|null $followUser */
    $followUser = $this->getUserManager()->find($follow_id);
    $user->addFollowing($followUser);
    $this->getUserManager()->updateUser($user);
  }

  #[\Behat\Step\Then('/^user "([^"]*)" with email "([^"]*)" should exist$/')]
  public function userWithUsernameWithEmailShouldExist(string $username, string $email): void
  {
    $em = $this->getManager();

    /** @var User|null $user */
    $user = $em->getRepository(User::class)->findOneBy([
      'username' => $username,
    ]);

    Assert::assertInstanceOf(User::class, $user);
    Assert::assertEquals($email, $user->getEmail());
  }

  #[\Behat\Step\Then('the user :user_name should have a last login date with the value :date')]
  public function theUserShouldHaveALastLoginDate(string $user_name, string $date): void
  {
    $user = $this->getUserManager()->findUserByUsername($user_name);
    Assert::assertEquals('null' === $date ? '' : $date, $user?->getLastLogin()?->getTimestamp() ?? '');
  }

  #[\Behat\Step\Then('the user :user_name should have a verification status of :verification_state')]
  public function theUserShouldHaveAVerificationStatus(string $user_name, string $verification_state): void
  {
    $user = $this->getUserManager()->findUserByUsername($user_name);
    Assert::assertEquals('true' === $verification_state, $user->isVerified());
  }

  #[\Behat\Step\Then('the user :user_name should have a verification email requested at :date')]
  public function theUserShouldHaveAVerificationEmailRequestedAt(string $user_name, string $date): void
  {
    $user = $this->getUserManager()->findUserByUsername($user_name);
    Assert::assertEquals('null' === $date ? '' : $date, $user->getVerificationRequestedAt()?->getTimestamp() ?? '');
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Surveys
  // -------------------------------------------------------------------------------------------------------------------
  #[\Behat\Step\Given('/^there are surveys:$/')]
  public function thereAreSurveys(TableNode $table): void
  {
    $em = $this->getManager();
    foreach ($table->getHash() as $survey_config) {
      $survey = new Survey();
      $survey->setLanguageCode($survey_config['language code']);
      $survey->setUrl($survey_config['url']);
      $survey->setFlavor($this->getFlavorRepository()->getFlavorByName($survey_config['flavor'] ?? ''));
      $survey->setPlatform($survey_config['platform'] ?? '');
      $em->persist($survey);
    }

    $em->flush();
    $this->getManager()->flush();
  }

  // -------------------------------------------------------------------------------------------------------------------
  //
  // -------------------------------------------------------------------------------------------------------------------
  #[\Behat\Step\Given('/^there are studio join requests:$/')]
  public function thereAreStudioJoinRequests(TableNode $table): void
  {
    $em = $this->getManager();

    foreach ($table->getHash() as $joinRequestConfig) {
      /** @var User|null $user */
      $user = $this->getUserManager()->findUserByUsername($joinRequestConfig['User']);
      if (!$user) {
        throw new \RuntimeException('User not found: '.$joinRequestConfig['User']);
      }

      $studio = $this->getStudioManager()->findStudioByName($joinRequestConfig['Studio']);
      if (!$studio instanceof Studio) {
        throw new \RuntimeException('Studio not found: '.$joinRequestConfig['Studio']);
      }

      $joinRequest = new StudioJoinRequest();
      $joinRequest->setUser($user);
      $joinRequest->setStudio($studio);
      $joinRequest->setStatus($joinRequestConfig['Status']);
      if (isset($joinRequestConfig['created_at'])) {
        $joinRequest->setCreatedAt(new \DateTime($joinRequestConfig['created_at'], new \DateTimeZone('UTC')));
      }
      if (isset($joinRequestConfig['id'])) {
        MyUuidGenerator::setNextValue($joinRequestConfig['id']);
      }
      $em->persist($joinRequest);
    }

    $em->flush();
  }

  /**
   * @throws \DateMalformedStringException
   */
  #[\Behat\Step\Given('/^there are studio invites:$/')]
  public function thereAreStudioInvites(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $studio = $this->getManager()->getRepository(Studio::class)->findOneBy(['name' => $config['studio_name']]);
      if (!$studio instanceof Studio) {
        throw new \RuntimeException('Studio not found: '.$config['studio_name']);
      }

      if (isset($config['id'])) {
        MyUuidGenerator::setNextValue($config['id']);
      }

      $this->getManager()->persist(new StudioInvite(
        $studio,
        $config['code'],
        null,
        isset($config['max_uses']) && '' !== $config['max_uses'] ? (int) $config['max_uses'] : null,
        isset($config['expires_at']) && '' !== $config['expires_at'] ? new \DateTime($config['expires_at']) : null,
      ));
    }

    $this->getManager()->flush();
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  MaintenanceInformation
  // -------------------------------------------------------------------------------------------------------------------
  #[\Behat\Step\Given('/^there are maintenance information:$/')]
  public function thereAreMaintenanceInformation(TableNode $table): void
  {
    $em = $this->getManager();
    foreach ($table->getHash() as $maintenanceinformation_config) {
      $maintenanceInformation = new MaintenanceInformation();
      $maintenance_start = $maintenanceinformation_config['Maintenance Start'];
      $format = 'Y-m-d';
      $date = \DateTime::createFromFormat($format, $maintenance_start) ?: null;
      $maintenanceInformation->setLtmMaintenanceStart($date);
      $maintenance_end = $maintenanceinformation_config['Maintenance End'];
      $date = \DateTime::createFromFormat($format, $maintenance_end) ?: null;
      $maintenanceInformation->setLtmMaintenanceEnd($date);
      $maintenanceInformation->setLtmAdditionalInformation($maintenanceinformation_config['Additional Information']);
      $maintenanceInformation->setLtmCode('maintenanceinformations.maintenance_information.feature_'.$maintenanceinformation_config['Id']);
      $maintenanceInformation->setIcon($maintenanceinformation_config['Icon']);
      $maintenanceInformation->setActive('true' === $maintenanceinformation_config['Active']);
      $maintenanceInformation->setInternalTitle($maintenanceinformation_config['Title']);
      $em->persist($maintenanceInformation);
    }

    $em->flush();
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Projects
  // -------------------------------------------------------------------------------------------------------------------
  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are projects:$/')]
  public function thereAreProjects(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $inserted_project = $this->insertProject($config, false);
      $this->projects[] = $inserted_project;
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the not-for-kids status of project "([^"]*)" is set to "([^"]*)"$/')]
  public function theNotForKidsStatusOfProjectIsSetTo(string $project_id, string $value): void
  {
    $em = $this->getManager();
    $project = $em->getRepository(Project::class)->find($project_id);
    Assert::assertNotNull($project, sprintf('Project "%s" not found', $project_id));
    $project->setNotForKids((int) $value);
    $em->flush();
  }

  #[\Behat\Step\Given('/^there are project code statistics:$/')]
  public function thereAreProjectCodeStatistics(TableNode $table): void
  {
    $em = $this->getManager();
    $cleared_project_ids = [];
    foreach ($table->getHash() as $config) {
      $project = $em->getRepository(Project::class)->find($config['project_id']);
      Assert::assertNotNull($project, sprintf('Project "%s" not found for code statistics fixture', $config['project_id']));

      if (!in_array($config['project_id'], $cleared_project_ids, true)) {
        foreach ($em->getRepository(ProjectCodeStatistics::class)->findBy(['project' => $project]) as $existing_stats) {
          $em->remove($existing_stats);
        }

        $cleared_project_ids[] = $config['project_id'];
      }

      $stats = new ProjectCodeStatistics();
      $stats->setProject($project);
      $stats->setScenes((int) ($config['scenes'] ?? 0));
      $stats->setScripts((int) ($config['scripts'] ?? 0));
      $stats->setBricks((int) ($config['bricks'] ?? 0));
      $stats->setObjects((int) ($config['objects'] ?? 0));
      $stats->setLooks((int) ($config['looks'] ?? 0));
      $stats->setSounds((int) ($config['sounds'] ?? 0));
      $stats->setGlobalVariables((int) ($config['global_variables'] ?? 0));
      $stats->setLocalVariables((int) ($config['local_variables'] ?? 0));
      $stats->setScoreAbstraction((int) ($config['score_abstraction'] ?? 0));
      $stats->setScoreParallelism((int) ($config['score_parallelism'] ?? 0));
      $stats->setScoreSynchronization((int) ($config['score_synchronization'] ?? 0));
      $stats->setScoreLogicalThinking((int) ($config['score_logical_thinking'] ?? 0));
      $stats->setScoreFlowControl((int) ($config['score_flow_control'] ?? 0));
      $stats->setScoreUserInteractivity((int) ($config['score_user_interactivity'] ?? 0));
      $stats->setScoreDataRepresentation((int) ($config['score_data_representation'] ?? 0));
      $stats->setScoreBonus((int) ($config['score_bonus'] ?? 0));
      $stats->setScoringVersion((string) ($config['scoring_version'] ?? CodeStatisticsParser::CURRENT_SCORING_VERSION));
      // e.g. "SetXBrick:2,WaitBrick:1"
      $brick_counts = [];
      foreach (array_filter(explode(',', (string) ($config['brick_counts'] ?? ''))) as $pair) {
        [$brick_type, $count] = explode(':', trim($pair)) + [1 => '1'];
        $brick_counts[$brick_type] = (int) $count;
      }
      $stats->setBrickCounts($brick_counts);

      $em->persist($stats);
    }

    $em->flush();
  }

  #[\Behat\Step\Given('/^the project "([^"]*)" has the description:$/')]
  public function theProjectHasTheDescription(string $project_name, PyStringNode $description): void
  {
    $project = $this->getProjectManager()->findOneByName($project_name);
    Assert::assertNotNull($project, 'Project not found: '.$project_name);
    $project->setDescription((string) $description);
    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^project "([^"]*)" has extracted code xml:$/')]
  public function projectHasExtractedCodeXml(string $project_id, PyStringNode $xml): void
  {
    $extract_dir = $this->EXTRACT_RESOURCES_DIR.$project_id.'/';
    if (!is_dir($extract_dir)) {
      mkdir($extract_dir, 0777, true);
    }

    file_put_contents($extract_dir.'code.xml', (string) $xml);
  }

  #[\Behat\Step\Given('/^project "([^"]*)" has no extracted files$/')]
  public function projectHasNoExtractedFiles(string $project_id): void
  {
    $extract_dir = $this->EXTRACT_RESOURCES_DIR.$project_id.'/';
    if (is_dir($extract_dir)) {
      FileHelper::emptyDirectory($extract_dir);
      rmdir($extract_dir);
    }
  }

  #[\Behat\Step\Given('/^project "([^"]*)" has a screenshot$/')]
  public function projectHasAScreenshot(string $project_id): void
  {
    $this->service(ScreenshotRepository::class)->saveProjectAssets($this->FIXTURES_DIR.'AvatarImages/logo.png', $project_id);
  }

  #[\Behat\Step\Then('/^the images of project "([^"]*)" should( not)? be in the public folders$/')]
  public function theImagesOfProjectShouldBeInThePublicFolders(string $project_id, string $not = ''): void
  {
    foreach (['catrobat.screenshot.dir', 'catrobat.thumbnail.dir'] as $dir) {
      $images = glob($this->getSymfonyParameterAsString($dir).'screen_'.$project_id.'[-.]*');
      Assert::assertIsArray($images);
      Assert::assertSame('' === $not, [] !== $images, implode(', ', $images));
    }
  }

  #[\Behat\Step\Then('/^the following projects exist in the database:$/')]
  public function theFollowingProjectsExistInTheDatabase(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->assertProject($config);
    }
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are "([^"]*)" similar projects$/')]
  public function thereAreNumberOfSimilarProjects(string $num_of_projects): void
  {
    for ($project = 1; $project <= $num_of_projects; ++$project) {
      $project_info = ['name' => 'basic '.$project];
      $inserted_project = $this->insertProject($project_info, false);
      $this->projects[] = $inserted_project;
    }

    $this->getManager()->flush();
  }

  public function getProjects(): array
  {
    return $this->projects;
  }

  public function getFeaturedProjects(): array
  {
    return $this->featured_projects;
  }

  public function getMediaFiles(): array
  {
    return $this->media_files;
  }

  public function getUsers(): array
  {
    $users = $this->users;
    unset($this->users);

    /** @var User|null $user */
    foreach ($users as $user) {
      $this->users[] = $this->getUserManager()->find($user->getId());
    }

    return $this->users;
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are downloadable projects:$/')]
  public function thereAreDownloadableProjects(TableNode $table): void
  {
    $file_repo = $this->getFileRepository();
    foreach ($table->getHash() as $config) {
      $project = $this->insertProject($config, false);
      $file_repo->saveProjectZipFile(new File($this->FIXTURES_DIR.'test.catrobat'), $project->getId());
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are featured projects:$/')]
  #[\Behat\Step\Given('/^following projects are featured:$/')]
  public function thereAreFeaturedProjects(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $project = $this->insertFeaturedProject($config, false);
      $this->featured_projects[] = $project;
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are featured banners:$/')]
  public function thereAreFeaturedBanners(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertFeaturedBanner($config, false);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are feature flags:$/')]
  public function thereAreFeatureFlags(TableNode $table): void
  {
    $manager = $this->getFeatureFlagManager();
    foreach ($table->getHash() as $config) {
      $manager->setFlagValue($config['name'], (bool) $config['value']);
    }
  }

  #[\Behat\Step\Given('/^there are example projects:$/')]
  #[\Behat\Step\Given('/^following projects are examples:$/')]
  public function thereAreExampleProjects(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertExampleProject($config, false);
    }

    $this->getManager()->flush();
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are projects with a large description:$/')]
  public function thereAreProjectsWithALargeDescription(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $config['description'] = str_repeat('10 chars !', 950).'the end of the description';
      $this->insertProject($config, false);
    }

    $this->getManager()->flush();
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^I have a project "([^"]*)" with id "([^"]*)"$/')]
  public function iHaveAProjectWithId(string $name, string $id): void
  {
    $config = [
      'id' => $id,
      'name' => $name,
    ];
    $this->insertProject($config);
    $this->getFileRepository()->saveProjectZipFile(
      new File($this->FIXTURES_DIR.'test.catrobat'),
      $id
    );
  }

  #[\Behat\Step\Given('/^project "([^"]*)" is not visible$/')]
  public function projectIsNotVisible(string $project_name): void
  {
    $project = $this->getProjectManager()->findOneByName($project_name);
    Assert::assertNotNull($project, 'There is no project named '.$project_name);
    $project->setVisible(false);
    $this->getManager()->persist($project);
    $this->getManager()->flush();
  }

  #[\Behat\Step\Then('/^there should be "([^"]*)" projects in the database$/')]
  public function thereShouldBeProjectsInTheDatabase(string $number_of_projects): void
  {
    $projects = $this->getProjectManager()->findAll();
    Assert::assertCount((int) $number_of_projects, $projects);
  }

  #[\Behat\Step\Then('/^the project should not be tagged$/')]
  public function theProjectShouldNotBeTagged(): void
  {
    $project_tags = $this->getProjectManager()->findAll()[0]->getTags();
    Assert::assertEmpty($project_tags, 'The project is tagged but should not be tagged');
  }

  #[\Behat\Step\Then('/^the project should be tagged with "([^"]*)" in the database$/')]
  public function theProjectShouldBeTaggedWithInTheDatabase(string $tags_as_string): void
  {
    $project_tags = $this->getProjectManager()->findAll()[0]->getTags() ?? [];
    $tags = explode(',', $tags_as_string);
    Assert::assertEquals(count($tags), is_countable($project_tags) ? count($project_tags) : 0, 'Too much or too less tags found!');

    foreach ($project_tags as $project_tag) {
      /* @var Tag $project_tag */
      Assert::assertTrue(
        in_array($project_tag->getInternalTitle(), $tags, true),
        'The tag is not found!'
      );
    }
  }

  #[\Behat\Step\Then('the project should have no extension')]
  public function theProjectShouldHaveNoExtension(): void
  {
    /** @var Project $project */
    $project = $this->getProjectManager()->findAll()[0];
    Assert::assertTrue($project->getExtensions()->isEmpty());
  }

  /**
   * @throws ORMException
   */
  #[\Behat\Step\Then('the project :id should have :downloads downloads')]
  public function theProjectShouldHaveDownloads(string $id, string $downloads): void
  {
    /** @var Project $project */
    $project = $this->getProjectManager()->find($id);
    $this->getManager()->refresh($project);
    Assert::assertEquals($downloads, $project->getDownloads());
  }

  #[\Behat\Step\Then('the project with name :name should have :number_of_tags tags')]
  public function theProjectWithNameShouldHaveTags(string $name, int $number_of_tags): void
  {
    $project = $this->getProjectManager()->findOneByName($name);
    Assert::assertCount($number_of_tags, $project->getTags());
  }

  #[\Behat\Step\Then('the project with name :name should have :number_of_extensions extensions')]
  public function theProjectWithNameShouldHaveExtensions(string $name, int $number_of_extensions): void
  {
    $project = $this->getProjectManager()->findOneByName($name);
    Assert::assertCount($number_of_extensions, $project->getExtensions());
  }

  #[\Behat\Step\Then('the embroidery project should have the :extension file extension')]
  public function theEmbroideryProjectShouldHaveTheExtension(string $extension): void
  {
    $project_extensions = $this->getProjectManager()->findOneByName('ZigZag Stich')->getExtensions();
    foreach ($project_extensions as $project_extension) {
      /* @var $project_extension Extension */
      Assert::assertStringContainsString($project_extension->getInternalTitle(), $extension, 'The Extension was not found!');
    }
  }

  /**
   * @throws ORMException
   */
  #[\Behat\Step\Then('the project with id :id should be marked with :arg2 extensions in the database')]
  public function theProjectShouldBeMarkedWithExtensionsInTheDatabase(string $id, string $count): void
  {
    $project = $this->getProjectManager()->find($id);
    Assert::assertNotNull($project, 'Project not found');
    $this->getManager()->refresh($project);
    $project_extensions = $project->getExtensions();
    Assert::assertCount((int) $count, $project_extensions, 'Too much or too less extensions found!');
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Comments
  // -------------------------------------------------------------------------------------------------------------------
  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are comments:$/')]
  public function thereAreComments(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertUserComment($config, false);
    }

    $this->getManager()->flush();
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Notifications
  // -------------------------------------------------------------------------------------------------------------------
  #[\Behat\Step\Given('/^there is a notification that "([^"]*)" follows "([^"]*)"$/')]
  public function thereAreFollowNotifications(string $username, string $username_to_follow): void
  {
    /** @var User $user_to_follow */
    $user_to_follow = $this->getUserManager()->findUserByUsername($username_to_follow);

    /** @var User|null $user */
    $user = $this->getUserManager()->findUserByUsername($username);

    Assert::assertNotNull($user, 'user is null');

    $notification = new FollowNotification($user_to_follow, $user);

    $this->getManager()->persist($notification);
    $this->getManager()->flush();
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Statistics
  // -------------------------------------------------------------------------------------------------------------------
  #[\Behat\Step\Given('/^there are media categories:$/')]
  public function thereAreMediaCategories(TableNode $table): void
  {
    $em = $this->getManager();
    foreach ($table->getHash() as $row) {
      $category = new MediaCategory();
      if (isset($row['id'])) {
        MyUuidGenerator::setNextValue($row['id']);
      }
      $category->setName($row['name']);
      $category->setDescription($row['description'] ?? '');
      $category->setPriority((int) ($row['priority'] ?? 0));

      $em->persist($category);
      $em->flush();
    }
  }

  #[\Behat\Step\Given('/^there are media assets:$/')]
  public function thereAreMediaAssets(TableNode $table): void
  {
    $em = $this->getManager();
    $flavor_repo = $this->getFlavorRepository();
    foreach ($table->getHash() as $row) {
      $asset = new MediaAsset();
      if (isset($row['id'])) {
        MyUuidGenerator::setNextValue($row['id']);
      }
      $asset->setName($row['name']);
      $asset->setExtension($row['extension'] ?? 'png');
      $asset->setFileType(MediaFileType::from($row['file_type']));
      $asset->setDownloads((int) ($row['downloads'] ?? 0));
      $asset->setAuthor($row['author'] ?? '');
      $asset->setActive((bool) ($row['active'] ?? true));

      // Set category
      $category = $em->getRepository(MediaCategory::class)->find($row['category']);
      Assert::assertNotNull($category, 'Category not found: '.$row['category']);
      $asset->setCategory($category);

      // Set flavors
      if (!empty($row['flavors'])) {
        foreach (explode(',', $row['flavors']) as $flavor_name) {
          $flavor = $flavor_repo->getFlavorByName(trim($flavor_name));
          if ($flavor instanceof \App\DB\Entity\Flavor) {
            $asset->addFlavor($flavor);
          }
        }
      }

      $em->persist($asset);
      $em->flush();

      if (!empty($row['file'])) {
        $this->service(MediaAssetRepository::class)->saveFile(new File($this->FIXTURES_DIR.$row['file']), $asset->getId(), $asset->getExtension());
      }
    }
  }

  #[\Behat\Step\Then('the media asset :id should have :downloads downloads')]
  public function theMediaAssetShouldHaveDownloads(string $id, string $downloads): void
  {
    $asset = $this->service(MediaAssetRepository::class)->find($id);
    Assert::assertNotNull($asset, 'Media asset not found: '.$id);
    $this->getManager()->refresh($asset);
    Assert::assertEquals($downloads, $asset->getDownloads());
  }

  #[\Behat\Step\Given('/^there are flavors:$/')]
  public function thereAreFlavors(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertFlavor($config, false);
    }

    $this->getManager()->flush();
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are likes:$/')]
  public function thereAreLikes(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertProjectLike($config, false);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are tags:$/')]
  public function thereAreTags(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertTag($config, false);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are extensions:$/')]
  public function thereAreExtensions(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertExtension($config, false);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are forward remix relations:$/')]
  public function thereAreForwardRemixRelations(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertForwardRemixRelation($config, false);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are backward remix relations:$/')]
  public function thereAreBackwardRemixRelations(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertBackwardRemixRelation($config, false);
    }

    $this->getManager()->flush();
  }

  /**
   * Columns: id, name, username, and optionally "imported as" (the id of the Catrobat project imported from it).
   */
  #[\Behat\Step\Given('/^there are Scratch projects:$/')]
  public function thereAreScratchProjects(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $scratch_project = new ScratchProject((string) $config['id']);
      $scratch_project->setName($config['name'] ?? null)->setUsername($config['username'] ?? null);
      $this->getManager()->persist($scratch_project);

      if ('' !== ($config['imported as'] ?? '')) {
        $project = $this->getProjectManager()->find((string) $config['imported as']);
        Assert::assertNotNull($project, 'project '.$config['imported as'].' not found');
        $project->setScratchId((int) $config['id']);
      }
    }

    $this->getManager()->flush();
  }

  /**
   * The fake Scratch (FakeScratchFetcher) reports this modification time from now on, e.g. "2025-01-01T00:00:00.000Z".
   */
  #[\Behat\Step\Given('the Scratch project :scratch_id was modified on Scratch at :modified')]
  public function theScratchProjectWasModifiedOnScratchAt(int $scratch_id, string $modified): void
  {
    FakeScratchFetcher::setModified($scratch_id, $modified);
  }

  #[\Behat\Step\Given('/^there are Scratch remix relations:$/')]
  public function thereAreScratchRemixRelations(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->insertScratchRemixRelation($config, false);
    }

    $this->getManager()->flush();
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are project reactions:$/')]
  public function thereAreProjectReactions(TableNode $table): void
  {
    $em = $this->getManager();

    foreach ($table->getHash() as $data) {
      $project = $this->getProjectManager()->find($data['project']);
      if (!$project instanceof Project) {
        throw new \Exception('Project with id '.$data['project'].' does not exist.');
      }

      /** @var User|null $user */
      $user = $this->getUserManager()->findUserByUsername($data['user']);
      if (null === $user) {
        throw new \Exception('User with username '.$data['user'].' does not exist.');
      }

      $type = $data['type'];
      if (ctype_digit((string) $type)) {
        $type = (int) $type;
      } else {
        $type = array_search($type, ProjectLike::$TYPE_NAMES, true);
        if (false === $type) {
          throw new \Exception('Unknown type "'.$data['type'].'" given.');
        }
        $type = (int) $type;
      }

      if (!ProjectLike::isValidType($type)) {
        throw new \Exception('Unknown type "'.$data['type'].'" given.');
      }

      $like = new ProjectLike($project, $user, $type);

      if (array_key_exists('created at', $data) && ('' !== trim($data['created at']) && '0' !== trim($data['created at']))) {
        $like->setCreatedAt(new \DateTime($data['created at'], new \DateTimeZone('UTC')));
      }

      $em->persist($like);
    }

    $em->flush();
  }

  #[\Behat\Step\Given('/^there are catro notifications:$/')]
  public function thereAreCatroNotifications(TableNode $table): void
  {
    $em = $this->getManager();
    $notifications = $table->getHash();

    foreach ($notifications as $notification) {
      /** @var User|null $user */
      $user = $this->getUserManager()->findUserByUsername($notification['user']);

      Assert::assertNotNull($user, 'user is null');

      switch ($notification['type']) {
        case 'comment':
          /** @var UserComment $comment */
          $comment = $em->getRepository(UserComment::class)->find($notification['commentID']);
          $to_create = new CommentNotification($user, $comment);
          break;
        case 'follower':
          /** @var User $follower */
          $follower = $this->getUserManager()->find($notification['follower_id']);
          $to_create = new FollowNotification($user, $follower);
          break;
        case 'like':
          /** @var User $liker */
          $liker = $this->getUserManager()->find($notification['like_from']);

          $project = $this->getProjectManager()->find($notification['project_id']);
          $to_create = new LikeNotification($user, $liker, $project);
          break;
        case 'follow_project':
          $project = $this->getProjectManager()->find($notification['project_id']);
          $to_create = new NewProjectNotification($user, $project);
          break;
        case 'broadcast':
          $to_create = new BroadcastNotification($user, 'title_deprecated', $notification['message']);
          break;
        case 'remix':
          /** @var Project $parent_project */
          $parent_project = $this->getProjectManager()->find($notification['parent_project']);
          /** @var Project $child_project */
          $child_project = $this->getProjectManager()->find($notification['child_project']);
          $to_create = new RemixNotification($user, $parent_project->getUser(), $parent_project, $child_project);
          break;
        case 'moderation':
          $to_create = new ModerationNotification(
            $user,
            $notification['content_type'] ?? 'project',
            $notification['content_id'] ?? null,
            $notification['action'] ?? 'auto_hidden',
            $notification['message'],
          );
          break;
        default:
          $to_create = new CatroNotification($user, $notification['title'], $notification['message']);
          break;
      }

      // Some specific id desired?
      if (isset($notification['id'])) {
        MyUuidGenerator::setNextValue((string) $notification['id']);
      }

      if (isset($notification['created_at']) && '' !== $notification['created_at']) {
        $to_create->setCreatedAt(new \DateTimeImmutable($notification['created_at'], new \DateTimeZone('UTC')));
      }
      if (isset($notification['seen'])) {
        $to_create->setSeen((bool) $notification['seen']);
      }

      $em->persist($to_create);
      $em->flush();
    }
  }

  #[\Behat\Step\Given('/^the following catro notifications exist in the database:$/')]
  public function followingCatroNotificationsExist(TableNode $table): void
  {
    $em = $this->getManager();
    $notifications = $table->getHash();

    foreach ($notifications as $notification) {
      $notification_found = $em->getRepository(CatroNotification::class)->find($notification['id']);
      Assert::assertNotNull($notification_found);
      if (isset($notification['seen'])) {
        Assert::assertEquals($notification['seen'], $notification_found->getSeen(), 'seen wrong'.$notification['seen'].'expected, but '.$notification_found->getSeen().'found');
      }
    }
  }

  #[\Behat\Step\Given('/^there are "([^"]*)"\+ notifications for "([^"]*)"$/')]
  public function thereAreNotificationsFor(string $count, string $username): void
  {
    $em = $this->getManager();

    /** @var User|null $user */
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertNotNull($user, 'user is null');

    for ($i = 0; $i < (int) $count; ++$i) {
      $to_create = new CatroNotification($user, 'Random Title', 'Random Text');
      $em->persist($to_create);
    }

    $em->flush();
  }

  #[\Behat\Step\Given('/^there are "([^"]*)" "([^"]*)" notifications for project "([^"]*)" from "([^"]*)"$/')]
  public function thereAreSpecificNotificationsFor(string $amount, string $type, string $project_name, string $username): void
  {
    $em = $this->getManager();

    /** @var User|null $user */
    $user = $this->getUserManager()->findUserByUsername($username);

    $project = $this->getProjectManager()->findOneByName($project_name);

    Assert::assertNotNull($user, 'user is null');

    for ($i = 0; $i < $amount; ++$i) {
      switch ($type) {
        case 'comment':
          $temp_comment = new UserComment();
          $temp_comment->setUsername($user->getUserIdentifier());
          $temp_comment->setUser($user);
          $temp_comment->setText('This is a comment');
          $temp_comment->setProject($project);
          $temp_comment->setUploadDate(new \DateTime());
          $em->persist($temp_comment);
          $to_create = new CommentNotification($project->getUser(), $temp_comment);
          $em->persist($to_create);
          break;

        case 'like':
          $to_create = new LikeNotification($project->getUser(), $user, $project);
          $em->persist($to_create);
          break;
        case 'remix':
          $to_create = new RemixNotification($project->getUser(), $user, $project, $project);
          $em->persist($to_create);
          break;
        case 'catro notifications':
          $to_create = new CatroNotification($user, 'Random Title', 'Random Text');
          $em->persist($to_create);
          break;
        default:
          throw new \InvalidArgumentException('Unknown type "'.$type.'" given.');
      }
    }

    $em->flush();
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^the users are created at:$/')]
  public function theUsersAreCreatedAt(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $this->getUserDataFixtures()->overwriteCreatedAt($config);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the projects are approved:$/')]
  public function theProjectsAreApproved(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      /** @var Project $project */
      $project = $this->getProjectManager()->find($config['id']);
      $project->setApproved(true);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the projects are auto-hidden:$/')]
  public function theProjectsAreAutoHidden(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      /** @var Project $project */
      $project = $this->getProjectManager()->find($config['id']);
      $project->setAutoHidden(true);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the comments are auto-hidden:$/')]
  public function theCommentsAreAutoHidden(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      /** @var UserComment $comment */
      $comment = $this->getManager()->getRepository(UserComment::class)->find($config['id']);
      $comment->setAutoHidden(true);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the users are approved:$/')]
  public function theUsersAreApproved(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      /** @var User $user */
      $user = $this->getUserManager()->findUserByUsername($config['name']);
      $user->setApproved(true);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the users are unverified:$/')]
  public function theUsersAreUnverified(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      /** @var User $user */
      $user = $this->getUserManager()->findUserByUsername($config['name']);
      $user->setVerified(false);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the users are profile-hidden:$/')]
  public function theUsersAreProfileHidden(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      /** @var User $user */
      $user = $this->getUserManager()->findUserByUsername($config['name']);
      $user->setProfileHidden(true);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Then('/^there should be "([^"]*)" users in the database$/')]
  public function thereShouldBeUsersInTheDatabase(string $number_of_users): void
  {
    $users = $this->getUserManager()->findAll();
    Assert::assertCount((int) $number_of_users, $users);
  }

  /**
   * @throws \DateMalformedStringException
   */
  #[\Behat\Step\Given('/^there are studios:$/')]
  public function thereAreStudios(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      if (array_key_exists('id', $config)) {
        MyUuidGenerator::setNextValue($config['id']);
      }

      $isPublic = filter_var($config['is_public'] ?? true, FILTER_VALIDATE_BOOLEAN);
      $allowComments = filter_var($config['allow_comments'] ?? true, FILTER_VALIDATE_BOOLEAN);
      $isEnabled = filter_var($config['is_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
      $autoHidden = filter_var($config['auto_hidden'] ?? false, FILTER_VALIDATE_BOOLEAN);

      $studio = new Studio()
        ->setName($config['name'])
        ->setDescription($config['description'] ?? '')
        ->setAllowComments($allowComments)
        ->setIsPublic($isPublic)
        ->setIsEnabled($isEnabled)
        ->setAutoHidden($autoHidden)
        ->setCreatedOn(
          isset($config['created_on']) ?
            new \DateTime($config['created_on'], new \DateTimeZone('UTC')) :
            new \DateTime('01.01.2013 12:00', new \DateTimeZone('UTC'))
        )
      ;
      $this->getManager()->persist($studio);
    }

    $this->getManager()->flush();
  }

  /**
   * @throws \DateMalformedStringException
   */
  #[\Behat\Step\Given('/^there are studio users:$/')]
  public function thereAreStudioUsers(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      if (array_key_exists('studio_name', $config)) {
        $studio = $this->getStudioManager()->findStudioByName($config['studio_name']);
      } else {
        $studio = $this->getStudioManager()->findStudioById($config['studio_id']);
      }
      /** @var User|null $user */
      $user = $this->getUserManager()->findUserByUsername($config['user']);

      $activity = new StudioActivity()
        ->setUser($user)
        ->setStudio($studio)
        ->setType('user')
        ->setCreatedOn(
          isset($config['created_on']) ?
          new \DateTime($config['created_on'], new \DateTimeZone('UTC')) :
          new \DateTime('01.01.2013 12:00', new \DateTimeZone('UTC'))
        )
      ;

      $this->getManager()->persist($activity);

      if (array_key_exists('id', $config)) {
        MyUuidGenerator::setNextValue($config['id']);
      }

      $studio_user = new StudioUser()
        ->setUser($user)
        ->setStudio($studio)
        ->setRole($config['role'] ?? 'member')
        ->setActivity($activity)
        ->setStatus($config['status'] ?? 'active')
        ->setCreatedOn(
          isset($config['created_on']) ?
          new \DateTime($config['created_on'], new \DateTimeZone('UTC')) :
          new \DateTime('01.01.2013 12:00', new \DateTimeZone('UTC'))
        )
      ;

      $this->getManager()->persist($studio_user);
    }

    $this->getManager()->flush();
  }

  /**
   * Creates users Member1 … MemberN, who joined the studio one minute apart in that order.
   */
  #[\Behat\Step\Given('/^there are (\d+) members in the studio "([^"]*)"$/')]
  public function thereAreMembersInTheStudio(string $count, string $studio_name): void
  {
    $users = [['name']];
    $members = [['studio_name', 'user', 'created_on']];
    $joined_after = new \DateTimeImmutable('2014-01-01 12:00');
    for ($i = 1; $i <= (int) $count; ++$i) {
      $users[] = ['Member'.$i];
      $members[] = [$studio_name, 'Member'.$i, $joined_after->modify(sprintf('+%d minutes', $i))->format('Y-m-d H:i:s')];
    }

    $this->thereAreUsers(new TableNode($users));
    /** @var list<list<string>> $member_rows */
    $member_rows = $members;
    $this->thereAreStudioUsers(new TableNode($member_rows));
  }

  /**
   * Creates users Requester1 … RequesterN with pending join requests for the studio.
   */
  #[\Behat\Step\Given('/^there are (\d+) pending join requests for the studio "([^"]*)"$/')]
  public function thereArePendingJoinRequestsForTheStudio(string $count, string $studio_name): void
  {
    $users = [['name']];
    $requests = [['User', 'Studio', 'Status', 'created_at', 'id']];
    $requested_at = new \DateTimeImmutable('2026-01-01 12:00', new \DateTimeZone('UTC'));
    for ($i = 1; $i <= (int) $count; ++$i) {
      $users[] = ['Requester'.$i];
      $requests[] = [
        'Requester'.$i,
        $studio_name,
        StudioJoinRequest::STATUS_PENDING,
        $requested_at->modify(sprintf('+%d minutes', $i))->format('Y-m-d H:i:s'),
        sprintf('00000000-0000-4000-8000-%012d', $i),
      ];
    }

    $this->thereAreUsers(new TableNode($users));
    $this->thereAreStudioJoinRequests(new TableNode($requests));
  }

  #[\Behat\Step\Given('/^there are studio projects:$/')]
  public function thereAreStudioProjects(TableNode $table): void
  {
    $studioManager = $this->getStudioManager();
    \assert(null !== $studioManager);

    foreach ($table->getHash() as $config) {
      if (array_key_exists('id', $config)) {
        MyUuidGenerator::setNextValue($config['id']);
      }

      if (array_key_exists('studio_name', $config)) {
        $studio = $studioManager->findStudioByName($config['studio_name']);
      } else {
        $studio = $studioManager->findStudioById($config['studio_id']);
      }
      $projectName = $config['project_name'] ?? $config['project'];
      $project = $this->getProjectManager()->findOneByName($projectName);
      /** @var User|null $user */
      $user = $this->getUserManager()->findUserByUsername($config['user']);

      $studio_project = $studioManager->addProjectToStudio($user, $studio, $project);
      $this->getManager()->persist($studio_project);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are studio comments:$/')]
  public function thereAreStudioComments(TableNode $table): void
  {
    $studioManager = $this->getStudioManager();
    \assert(null !== $studioManager);

    foreach ($table->getHash() as $config) {
      if (array_key_exists('studio_name', $config)) {
        $studio = $studioManager->findStudioByName($config['studio_name']);
      } else {
        $studio = $studioManager->findStudioById($config['studio_id']);
      }
      /** @var User|null $user */
      $user = $this->getUserManager()->findUserByUsername($config['user']);

      if (array_key_exists('id', $config)) {
        // Create comment directly to ensure the forced ID is applied to the comment
        // (addCommentToStudio creates an activity first, which would consume the UUID)
        if (!$user instanceof User) {
          throw new \RuntimeException('User not found: '.$config['user']);
        }
        MyUuidGenerator::setNextValue($config['id']);
        $comment = new UserComment();
        $comment->setStudio($studio);
        $comment->setText($config['comment']);
        $comment->setUser($user);
        $comment->setUploadDate(new \DateTime());
        $comment->setUsername($user->getUsername() ?? $config['user']);
        $this->getManager()->persist($comment);
      } else {
        $comment = $studioManager->addCommentToStudio($user, $studio, $config['comment']);
        \assert(null !== $comment);
        $this->getManager()->persist($comment);
      }
      if ('' !== ($config['parent_id'] ?? '')) {
        $comment->setParentId($config['parent_id']);
      }
      $comment->setAutoHidden('true' === ($config['auto_hidden'] ?? 'false'));
      $comment->setIsDeleted('true' === ($config['is_deleted'] ?? 'false'));
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^there are achievements:$/')]
  public function thereAreAchievements(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $achievement = new Achievement()
        ->setInternalTitle($config['internal_title'])
        ->setInternalDescription($config['internal_description'] ?? '')
        ->setTitleLtmCode($config['title_ltm_code'] ?? '')
        ->setDescriptionLtmCode($config['description_ltm_code'] ?? '')
        ->setBadgeSvgPath($config['badge_svg_path'] ?? UpdateAchievementsCommand::ACHIEVEMENT_IMAGE_ASSETS_PATH.'badge1.svg')
        ->setBadgeLockedSvgPath($config['badge_locked_svg_path'] ?? UpdateAchievementsCommand::ACHIEVEMENT_IMAGE_ASSETS_PATH.'badge1-locked.svg')
        ->setBannerSvgPath($config['banner_svg_path'] ?? UpdateAchievementsCommand::ACHIEVEMENT_IMAGE_ASSETS_PATH.'badge-banner.svg')
        ->setBannerColor($config['banner_color'] ?? '#00ff00')
        ->setEnabled((bool) ($config['enabled'] ?? true))
        ->setPriority((int) ($config['priority'] ?? 0))
      ;
      $this->getManager()->persist($achievement);
    }

    $this->getManager()->flush();
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are user achievements:$/')]
  public function thereAreUserAchievements(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      /** @var User|null $user */
      $user = $this->getUserManager()->findUserByUsername($config['user']);
      $achievement = $this->getAchievementManager()->findAchievementByInternalTitle($config['achievement']);
      $user_achievement = new UserAchievement()
        ->setUser($user)
        ->setAchievement($achievement)
        ->setSeenAt(empty($config['seen_at']) ? null : new \DateTime($config['seen_at']))
        ->setUnlockedAt(empty($config['unlocked_at']) ? new \DateTime('now') : new \DateTime($config['unlocked_at']))
      ;
      $this->getManager()->persist($user_achievement);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Then('there should be :number_of_achievements achievements in the database')]
  public function thereShouldBeAchievementsInTheDatabase(int $number_of_achievements): void
  {
    $achievements = $this->getAchievementManager()->findAllAchievements();
    Assert::assertCount($number_of_achievements, $achievements);
  }

  #[\Behat\Step\Then('there should be :number_of_tags tags in the database')]
  public function thereShouldBeTagsInTheDatabase(int $number_of_tags): void
  {
    $tags = $this->getTagRepository()->findAll();
    Assert::assertCount($number_of_tags, $tags);
  }

  #[\Behat\Step\Then('there should be :number_of_extensions extensions in the database')]
  public function thereShouldBeExtensionsInTheDatabase(int $number_of_extensions): void
  {
    $tags = $this->getExtensionRepository()->findAll();
    Assert::assertCount($number_of_extensions, $tags);
  }

  #[\Behat\Step\Then('there should be :number_of_flavors flavors in the database')]
  public function thereShouldBeFlavorsInTheDatabase(int $number_of_flavors): void
  {
    $tags = $this->getFlavorRepository()->findAll();
    Assert::assertCount($number_of_flavors, $tags);
  }

  #[\Behat\Step\Then('there should be :number_of_user_achievements user achievements in the database')]
  public function thereShouldBeUserAchievementsInTheDatabase(int $number_of_user_achievements): void
  {
    $user_achievements = $this->getAchievementManager()->findAllUserAchievements();
    Assert::assertCount($number_of_user_achievements, $user_achievements);
  }

  #[\Behat\Step\Then('there should be :number_of_cron_jobs cron jobs in the database')]
  public function thereShouldBeCronJobsInTheDatabase(int $number_of_cron_jobs): void
  {
    $cron_jobs = $this->getCronJobRepository()->findAll();
    Assert::assertCount($number_of_cron_jobs, $cron_jobs);
  }

  #[\Behat\Step\Given('I run the update achievements command')]
  public function iRunTheUpdateAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:update:achievements'],
      [],
      'Creating Achievements'
    );
  }

  #[\Behat\Step\Given('I run the update tags command')]
  public function iRunTheUpdateTagsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:update:tags'],
      [],
      'Creating Tags'
    );
  }

  #[\Behat\Step\Given('I run the update extensions command')]
  public function iRunTheUpdateExtensionsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:update:extensions'],
      [],
      'Creating Extensions'
    );
  }

  #[\Behat\Step\Given('I run the update flavors command')]
  public function iRunTheUpdateFlavorsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:update:flavors'],
      [],
      'Creating Flavors'
    );
  }

  #[\Behat\Step\Given('I run the update user ranking command')]
  public function iRunTheUpdateUserRankingCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:update:userranking'],
      [],
      'Updating user rankings'
    );
    // The command wrote in its own process; drop the users cached by the fixtures.
    $this->getManager()->clear();
  }

  #[\Behat\Step\Given('there are project downloads:')]
  public function thereAreProjectDownloads(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $project = $this->getProjectManager()->findOneByName($config['project']);
      Assert::assertNotNull($project, sprintf('Project "%s" not found', $config['project']));
      $download = new ProjectDownloads();
      $download->setProject($project);
      $download->setUser($this->getUserManager()->findUserByUsername($config['downloaded by']));
      $download->setType(ProjectDownloads::TYPE_PROJECT);
      $download->setDownloadedAt(new \DateTime(sprintf('-%d days', (int) $config['days ago'])));
      $this->getManager()->persist($download);
    }

    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('I run the cron job command')]
  public function iRunTheCronJobsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:cronjob'],
      [],
      'Updating user achievements'
    );
  }

  #[\Behat\Step\Given('I run the add bronze_user user achievements command')]
  public function iRunTheAddBronzeUserAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:achievement', 'bronze_user'],
      [],
      'Updating user achievements'
    );
  }

  #[\Behat\Step\Given('I run the add silver_user user achievements command')]
  public function iRunTheAddSilverUserAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:achievement', 'silver_user'],
      [],
      'Updating user achievements'
    );
  }

  #[\Behat\Step\Given('I run the add gold_user user achievements command')]
  public function iRunTheAddGoldUserAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:achievement', 'gold_user'],
      [],
      'Updating user achievements'
    );
  }

  #[\Behat\Step\Given('I run the add diamond_user user achievements command')]
  public function iRunTheAddDiamondUserAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:achievement', 'diamond_user'],
      [],
      'Updating user achievements'
    );
  }

  #[\Behat\Step\Given('I run the add verified_developer_silver user achievements command')]
  public function iRunTheAddVerifiedDeveloperSilverAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:achievement:verified_developer_silver'],
      [],
      'Updating user achievements'
    );
  }

  #[\Behat\Step\Given('I run the add verified_developer_gold user achievements command')]
  public function iRunTheAddVerifiedDeveloperGoldAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:achievement:verified_developer_gold'],
      [],
      'Updating user achievements'
    );
  }

  #[\Behat\Step\Given('I run the add perfect_profile user achievements command')]
  public function iRunTheAddPerfectProfileAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:achievement', 'perfect_profile'],
      [],
      'Updating user achievements'
    );
  }

  #[\Behat\Step\Given('I run the add translation user achievements command')]
  public function iRunTheAddTranslationAchievementsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:achievement:translation'],
      []
    );
  }

  #[\Behat\Step\Given('I run the refresh project extensions command')]
  public function iRunTheRefreshProjectExtensionsCommand(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:workflow:project:refresh_extensions'],
      [],
      'Refreshing project extensions'
    );
  }

  /**
   * Synchronously populates and refreshes the FOS Elastica indices so search
   * queries see fixture data immediately. Use after fixtures are persisted
   * and before any search assertions to avoid races with the default 1s ES
   * refresh interval.
   */
  #[\Behat\Step\Given('the search index is up-to-date')]
  public function theSearchIndexIsUpToDate(): void
  {
    CommandHelper::executeShellCommand(
      ['bin/console', 'fos:elastica:populate', '-q'],
      ['timeout' => 60],
      'Populating Elasticsearch index'
    );
  }

  /**
   * Makes every document indexed so far searchable. The Doctrine listener writes to Elasticsearch on flush,
   * but a document only becomes visible after the next index refresh (1 s by default, longer right after
   * the @BeforeFeature reset), so a fixed sleep races on slow CI runners.
   */
  #[\Behat\Step\Given('I wait for the search index to be updated')]
  public function iWaitForTheSearchIndexToBeUpdated(): void
  {
    /** @var IndexManager $index_manager */
    $index_manager = $this->getContainer()->get('fos_elastica.index_manager');
    foreach ($index_manager->getAllIndexes() as $index) {
      $index->refresh();
    }
  }

  #[\Behat\Step\Given('there are project machine translations:')]
  public function thereAreProjectMachineTranslations(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $project = $this->getProjectManager()->find($config['project_id']);
      $project_machine_translation = new ProjectMachineTranslation($project, $config['source_language'], $config['target_language']);
      $project_machine_translation->setCachedTranslation(
        ($config['cached_name'] ?? '') ?: null, ($config['cached_description'] ?? '') ?: null, ($config['cached_credits'] ?? '') ?: null,
        ProjectMachineTranslation::sourceHash($project),
      );
      $this->getManager()->persist($project_machine_translation);
    }

    $this->getManager()->flush();
  }

  /**
   * @throws ORMException
   */
  #[\Behat\Step\Then('there should be project machine translations:')]
  public function thereShouldBeProjectMachineTranslations(TableNode $table): void
  {
    $actual = [];
    foreach ($this->getManager()->getRepository(ProjectMachineTranslation::class)->findAll() as $translation) {
      // The returned entities may not be up to date
      $this->getManager()->refresh($translation);
      $actual[] = [
        'project_id' => $translation->getProject()->getId(),
        'source_language' => $translation->getSourceLanguage(),
        'target_language' => $translation->getTargetLanguage(),
        'cached_name' => $translation->getCachedName() ?? '',
        'cached_description' => $translation->getCachedDescription() ?? '',
        'cached_credits' => $translation->getCachedCredits() ?? '',
      ];
    }

    $expected = $table->getHash();
    sort($expected);
    sort($actual);
    Assert::assertEquals($expected, $actual);
  }

  #[\Behat\Step\Given('there are project custom translations:')]
  public function thereAreProjectCustomTranslations(TableNode $table): void
  {
    foreach ($table->getHash() as $config) {
      $project = $this->getProjectManager()->find($config['project_id']);
      $language = $config['language'];
      $name = '' === $config['name'] ? null : $config['name'];
      $description = '' === $config['description'] ? null : $config['description'];
      $credit = '' === $config['credit'] ? null : $config['credit'];

      $project_custom_translation = new ProjectCustomTranslation($project, $language);
      $project_custom_translation->setName($name);
      $project_custom_translation->setDescription($description);
      $project_custom_translation->setCredits($credit);
      $this->getManager()->persist($project_custom_translation);
    }

    $this->getManager()->flush();
  }

  /**
   * @throws ORMException
   */
  #[\Behat\Step\Then('there should be project custom translations:')]
  public function thereShouldBeProjectCustomTranslations(TableNode $table): void
  {
    $table_rows = $table->getHash();

    // The browser's save/delete request may still be in flight ("wait for AJAX" is a fixed
    // sleep), so poll the database until it matches instead of asserting a single snapshot.
    $deadline = microtime(true) + 10;
    do {
      $mismatch = $this->projectCustomTranslationsMismatch($table_rows);
      if (null === $mismatch) {
        return;
      }

      usleep(200_000);
    } while (microtime(true) < $deadline);

    Assert::fail($mismatch);
  }

  /**
   * @param array<int, array<string, string>> $table_rows
   */
  private function projectCustomTranslationsMismatch(array $table_rows): ?string
  {
    /** @var ProjectCustomTranslation[] $project_custom_translations */
    $project_custom_translations = $this->getManager()->getRepository(ProjectCustomTranslation::class)->findAll();
    try {
      // The returned entities may not be up to date
      foreach ($project_custom_translations as $translation) {
        $this->getManager()->refresh($translation);
      }
    } catch (EntityNotFoundException) {
      return 'a translation was deleted while being read';
    }

    if (count($project_custom_translations) !== count($table_rows)) {
      return sprintf('table has different number of rows: expected %d, found %d', count($table_rows), count($project_custom_translations));
    }

    foreach ($project_custom_translations as $translation) {
      $project_id = $translation->getProject()->getId();
      $language = $translation->getLanguage();
      $name = $translation->getName();
      $description = $translation->getDescription();
      $credit = $translation->getCredits();

      $matching_row = array_filter(
        $table_rows,
        static fn (array $row): bool => $project_id == $row['project_id']
          && $language == $row['language']
          && $name == $row['name']
          && $description == $row['description']
          && $credit == $row['credit']
      );

      if (1 !== count($matching_row)) {
        return 'row not found: '.$project_id;
      }
    }

    return null;
  }

  #[\Behat\Step\Given('the uploaded file :fileName exists')]
  public function theFileInTheFolderExists(string $filename): void
  {
    $filepath = $this->PUBLIC_DIR.$filename;
    Assert::assertFileExists($filepath, 'File should exist: '.$filepath);
  }

  #[\Behat\Step\Given('the uploaded file :fileName does not exist')]
  public function theFileInTheFolderDoesNotExists(string $filename): void
  {
    $filepath = $this->PUBLIC_DIR.$filename;
    Assert::assertFileDoesNotExist($filepath, 'File should not exist: '.$filepath);
  }

  #[\Behat\Step\Given('the studio with the name :name should exist with following values:')]
  public function theStudioWithNameShouldHaveValues(string $name, TableNode $table): void
  {
    $studioManager = $this->getStudioManager();
    \assert(null !== $studioManager);

    // The create page submits asynchronously (client-side image compression + fetch), so poll
    // instead of asserting instantly — a fixed wait in the feature races against slow CI runs.
    $studio = null;
    for ($attempt = 0; $attempt < 20 && null === $studio; ++$attempt) {
      $studio = $studioManager->findStudioByName($name);
      if (null === $studio) {
        usleep(500_000);
        $this->getManager()->clear();
      }
    }
    Assert::assertNotNull($studio, 'Studio does not exist!');
    foreach ($table->getHash() as $set) {
      $result = match ($set['key']) {
        'description' => $studio->getDescription(),
        'is_enabled' => $studio->isIsEnabled(),
        'enable_comments' => $studio->isAllowComments(),
        'is_public' => $studio->isIsPublic(),
        'cover_path' => $studio->getCoverAssetPath(),
        default => throw new \InvalidArgumentException(json_encode($set) ?: 'unknown key'),
      };
      switch ($set['key']) {
        case 'is_enabled':
        case 'enable_comments':
        case 'is_public':
          Assert::assertSame('true' === $set['value'], $result, 'Failed for: '.json_encode($set));
          break;
        case 'cover_path':
          if ($set['value']) {
            Assert::assertIsString($result);
            Assert::assertStringEndsWith($set['value'], $result, 'Failed for: '.json_encode($set));
          }
          break;
        default:
          Assert::assertSame($set['value'], $result, 'Failed for: '.json_encode($set));
      }
    }
  }

  #[\Behat\Step\Given('there are statistics with :user_count user and :project_count projects')]
  public function thereAreStatistics(string $user_count, string $project_count): void
  {
    $statistic = $this->getStatisticsRepository()->findOneBy(['id' => 1]);
    if (!$statistic instanceof Statistic) {
      $statistic = new Statistic();
    }
    $statistic->setUsers($user_count);
    $statistic->setProjects($project_count);
    $em = $this->getManager();
    $em->persist($statistic);
    $em->flush();
  }

  #[\Behat\Step\Then('There should be statistics with :user_count user and :project_count projects')]
  public function thereShouldBeStatistics(string $user_count, string $project_count): void
  {
    $statistic = $this->getStatisticsRepository()->findOneBy(['id' => 1]);
    Assert::assertNotNull($statistic, 'Statistics not found');
    $this->getManager()->refresh($statistic);
    Assert::assertSame($user_count, $statistic->getUsers(), 'Expected user count check failed');
    Assert::assertSame($project_count, $statistic->getProjects(), 'Expected project count check failed');
  }

  // ---------------------------------------------------------------------------
  // Moderation fixture steps
  // ---------------------------------------------------------------------------
  #[\Behat\Step\Given('/^the project "([^"]*)" is auto-hidden$/')]
  public function theProjectIsAutoHidden(string $project_name): void
  {
    $project = $this->getProjectManager()->findOneByName($project_name);
    Assert::assertNotNull($project, sprintf('Project "%s" not found', $project_name));
    $project->setAutoHidden(true);
    $this->getManager()->flush();
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should( not)? be approved$/')]
  public function theProjectShouldBeApproved(string $project_name, string $not = ''): void
  {
    $this->getManager()->clear(); // the request changed the row through another entity manager
    $project = $this->getProjectManager()->findOneByName($project_name);
    Assert::assertNotNull($project, sprintf('Project "%s" not found', $project_name));
    Assert::assertSame('' === $not, $project->getApproved());
  }

  #[\Behat\Step\Given('/^the comment "([^"]*)" is auto-hidden$/')]
  public function theCommentIsAutoHidden(string $comment_id): void
  {
    $comment = $this->getManager()->find(UserComment::class, $comment_id);
    Assert::assertNotNull($comment, sprintf('Comment %s not found', $comment_id));
    $comment->setAutoHidden(true);
    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the user "([^"]*)" profile is hidden$/')]
  public function theUserProfileIsHidden(string $username): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertNotNull($user, sprintf('User "%s" not found', $username));
    $user->setProfileHidden(true);
    $this->getManager()->flush();
  }

  #[\Behat\Step\Given('/^the studio "([^"]*)" is auto-hidden$/')]
  public function theStudioIsAutoHidden(string $studio_name): void
  {
    $repo = $this->getManager()->getRepository(Studio::class);
    $studio = $repo->findOneBy(['name' => $studio_name]);
    Assert::assertNotNull($studio, sprintf('Studio "%s" not found', $studio_name));
    $studio->setAutoHidden(true);
    $this->getManager()->flush();
  }

  /**
   * Supported columns:
   *   id, reporter, content_type, content_id, category, note,
   *   state, reporter_trust_score, created_at, resolved_at, resolved_by, flagged_assets (JSON)
   *
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are moderation reports:$/')]
  public function thereAreModerationReports(TableNode $table): void
  {
    $em = $this->getManager();

    foreach ($table->getHash() as $config) {
      $forced_id = (isset($config['id']) && '' !== trim($config['id'])) ? (string) $config['id'] : null;
      if (isset($config['reporter']) && '' !== trim($config['reporter'])) {
        $reporter = $this->findUserByUsernameOrId($config['reporter']);
        Assert::assertNotNull($reporter, sprintf('Reporter "%s" not found', $config['reporter']));
      } else {
        $reporter = null;
      }

      $content_type = strtolower((string) ($config['content_type'] ?? 'project'));
      $content_id = (string) ($config['content_id'] ?? '');
      $category = (string) ($config['category'] ?? 'spam');
      $note = $config['note'] ?? null;
      $state = $this->parseReportState((string) ($config['state'] ?? 'new'));
      $trust_score = isset($config['reporter_trust_score']) ? (float) $config['reporter_trust_score'] : 1.0;
      $resolution = $this->parseResolutionFields($config);
      $created_at = $resolution['created_at'];
      $resolved_at = $resolution['resolved_at'];
      $resolved_by = $resolution['resolved_by'];

      if (null !== $forced_id) {
        MyUuidGenerator::setNextValue($forced_id);
      }

      $report = new ContentReport();
      if ($reporter instanceof User) {
        $report->setReporter($reporter);
      }
      $report->setContentType($content_type);
      $report->setContentId($content_id);
      $report->setCategory($category);
      $report->setNote($note);
      if (isset($config['flagged_assets']) && '' !== $config['flagged_assets']) {
        $report->setFlaggedAssets(json_decode((string) $config['flagged_assets'], true, flags: JSON_THROW_ON_ERROR));
      }
      $report->setState($state);
      $report->setReporterTrustScore($trust_score);
      $report->setCreatedAt($created_at);
      if ($resolved_at instanceof \DateTime) {
        $report->setResolvedAt($resolved_at);
      }
      if ($resolved_by instanceof User) {
        $report->setResolvedBy($resolved_by);
      }

      $em->persist($report);
    }

    $em->flush();
  }

  /**
   * Supported columns:
   *   id, appellant, content_type, content_id, reason, state,
   *   created_at, resolved_at, resolved_by, resolution_note
   *
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^there are moderation appeals:$/')]
  public function thereAreModerationAppeals(TableNode $table): void
  {
    $em = $this->getManager();

    foreach ($table->getHash() as $config) {
      $forced_id = (isset($config['id']) && '' !== trim($config['id'])) ? (string) $config['id'] : null;

      $appellant_identifier = (string) ($config['appellant'] ?? '');
      $appellant = $this->findUserByUsernameOrId($appellant_identifier);
      Assert::assertNotNull($appellant, sprintf('Appellant "%s" not found', $appellant_identifier));

      $content_type = strtolower((string) ($config['content_type'] ?? 'project'));
      $content_id = (string) ($config['content_id'] ?? '');
      $reason = (string) ($config['reason'] ?? 'Please review');
      $state = $this->parseAppealState((string) ($config['state'] ?? 'pending'));
      $resolution_note = $config['resolution_note'] ?? null;
      $resolution = $this->parseResolutionFields($config);
      $created_at = $resolution['created_at'];
      $resolved_at = $resolution['resolved_at'];
      $resolved_by = $resolution['resolved_by'];

      if (null !== $forced_id) {
        MyUuidGenerator::setNextValue($forced_id);
      }

      $appeal = new ContentAppeal();
      $appeal->setAppellant($appellant);
      $appeal->setContentType($content_type);
      $appeal->setContentId($content_id);
      $appeal->setReason($reason);
      $appeal->setState($state);
      $appeal->setResolutionNote($resolution_note);
      $appeal->setCreatedAt($created_at);
      if ($resolved_at instanceof \DateTime) {
        $appeal->setResolvedAt($resolved_at);
      }
      if ($resolved_by instanceof User) {
        $appeal->setResolvedBy($resolved_by);
      }

      $em->persist($appeal);
    }

    $em->flush();
  }

  #[\Behat\Step\Then('/^moderation report "([^"]*)" should have state "([^"]*)"$/')]
  public function moderationReportShouldHaveState(string $report_id, string $expected_state): void
  {
    $this->getManager()->clear(); // the browser request changed the row in another process
    $report = $this->getManager()->find(ContentReport::class, $report_id);
    Assert::assertNotNull($report, sprintf('Report %s not found', $report_id));
    Assert::assertSame($this->parseReportState($expected_state), $report->getState());
  }

  #[\Behat\Step\Then('/^moderation appeal "([^"]*)" should have state "([^"]*)"$/')]
  public function moderationAppealShouldHaveState(string $appeal_id, string $expected_state): void
  {
    $this->getManager()->clear(); // the browser request changed the row in another process
    $appeal = $this->getManager()->find(ContentAppeal::class, $appeal_id);
    Assert::assertNotNull($appeal, sprintf('Appeal %s not found', $appeal_id));
    Assert::assertSame($this->parseAppealState($expected_state), $appeal->getState());
  }

  #[\Behat\Step\Then('/^moderation reports for "([^"]*)" "([^"]*)" should all have state "([^"]*)"$/')]
  public function moderationReportsForContentShouldHaveState(string $content_type, string $content_id, string $expected_state): void
  {
    $reports = $this->getManager()->getRepository(ContentReport::class)->findBy([
      'content_type' => strtolower($content_type),
      'content_id' => $content_id,
    ]);
    Assert::assertNotEmpty($reports, sprintf('No reports found for %s %s', $content_type, $content_id));

    $expected = $this->parseReportState($expected_state);
    foreach ($reports as $report) {
      Assert::assertSame($expected, $report->getState());
    }
  }

  #[\Behat\Step\Then('/^moderation appeals for "([^"]*)" "([^"]*)" should all have state "([^"]*)"$/')]
  public function moderationAppealsForContentShouldHaveState(string $content_type, string $content_id, string $expected_state): void
  {
    $appeals = $this->getManager()->getRepository(ContentAppeal::class)->findBy([
      'content_type' => strtolower($content_type),
      'content_id' => $content_id,
    ]);
    Assert::assertNotEmpty($appeals, sprintf('No appeals found for %s %s', $content_type, $content_id));

    $expected = $this->parseAppealState($expected_state);
    foreach ($appeals as $appeal) {
      Assert::assertSame($expected, $appeal->getState());
    }
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should be (hidden|visible)$/')]
  public function theProjectShouldBeHiddenOrVisible(string $project_identifier, string $visibility): void
  {
    $this->getManager()->clear(); // the browser request changed the row in another process
    $project = ctype_digit($project_identifier)
      ? $this->getProjectManager()->find($project_identifier)
      : $this->getProjectManager()->findOneByName($project_identifier);

    Assert::assertNotNull($project, sprintf('Project "%s" not found', $project_identifier));
    Assert::assertSame('hidden' === $visibility, $project->getAutoHidden());
  }

  #[\Behat\Step\Then('the project :id should have not_for_kids :value')]
  public function theProjectShouldHaveNotForKids(string $id, string $value): void
  {
    $this->getManager()->clear(); // the browser request changed the row in another process
    $project = $this->getProjectManager()->find($id);
    Assert::assertNotNull($project, sprintf('Project "%s" not found', $id));
    Assert::assertSame((int) $value, $project->getNotForKids());
  }

  #[\Behat\Step\Then('/^the comment "([^"]*)" should be (hidden|visible)$/')]
  public function theCommentShouldBeHiddenOrVisible(string $comment_id, string $visibility): void
  {
    $this->getManager()->clear(); // the browser request changed the row in another process
    $comment = $this->getManager()->find(UserComment::class, $comment_id);
    Assert::assertNotNull($comment, sprintf('Comment %s not found', $comment_id));
    Assert::assertSame('hidden' === $visibility, $comment->getAutoHidden());
  }

  #[\Behat\Step\Then('/^the user "([^"]*)" profile should be (hidden|visible)$/')]
  public function theUserProfileShouldBeHiddenOrVisible(string $user_identifier, string $visibility): void
  {
    $this->getManager()->clear(); // the browser request changed the row in another process
    $user = $this->findUserByUsernameOrId($user_identifier);
    Assert::assertNotNull($user, sprintf('User "%s" not found', $user_identifier));
    Assert::assertSame('hidden' === $visibility, $user->getProfileHidden());
  }

  #[\Behat\Step\Then('/^the user "([^"]*)" should have a moderation warning "([^"]*)"$/')]
  public function theUserShouldHaveAModerationWarning(string $user_identifier, string $message): void
  {
    $user = $this->findUserByUsernameOrId($user_identifier);
    Assert::assertNotNull($user, sprintf('User "%s" not found', $user_identifier));
    $warning = $this->getManager()->getRepository(ModerationNotification::class)->findOneBy([
      'user' => $user,
      'moderation_action' => [ReportProcessor::NOTIFICATION_ADMIN_WARNING, ReportProcessor::NOTIFICATION_ADMIN_HIDE_WARNING],
      'message' => $message,
    ]);
    Assert::assertNotNull($warning, sprintf('No moderation warning "%s" for user "%s"', $message, $user_identifier));
  }

  #[\Behat\Step\Then('/^the studio "([^"]*)" should be (hidden|visible)$/')]
  public function theStudioShouldBeHiddenOrVisible(string $studio_identifier, string $visibility): void
  {
    $repo = $this->getManager()->getRepository(Studio::class);
    $studio = $repo->find($studio_identifier);
    if (!$studio instanceof Studio) {
      $studio = $repo->findOneBy(['name' => $studio_identifier]);
    }

    Assert::assertNotNull($studio, sprintf('Studio "%s" not found', $studio_identifier));
    Assert::assertSame('hidden' === $visibility, $studio->getAutoHidden());
  }

  private function findUserByUsernameOrId(string $identifier): ?User
  {
    $user = $this->getUserManager()->findUserByUsername($identifier);
    if ($user instanceof User) {
      return $user;
    }

    return $this->getUserManager()->find($identifier);
  }

  /**
   * @param array<string, mixed> $config
   *
   * @return array{created_at: \DateTime, resolved_at: ?\DateTime, resolved_by: ?User}
   *
   * @throws \Exception
   */
  private function parseResolutionFields(array $config): array
  {
    $created_at = isset($config['created_at']) && '' !== trim((string) $config['created_at'])
      ? new \DateTime($config['created_at'], new \DateTimeZone('UTC'))
      : new \DateTime('now', new \DateTimeZone('UTC'));
    $resolved_at = isset($config['resolved_at']) && '' !== trim((string) $config['resolved_at'])
      ? new \DateTime($config['resolved_at'], new \DateTimeZone('UTC'))
      : null;

    if (isset($config['resolved_by']) && '' !== trim((string) $config['resolved_by'])) {
      $resolved_by = $this->findUserByUsernameOrId((string) $config['resolved_by']);
      Assert::assertNotNull($resolved_by, sprintf('Resolved-by user "%s" not found', $config['resolved_by']));
    } else {
      $resolved_by = null;
    }

    return ['created_at' => $created_at, 'resolved_at' => $resolved_at, 'resolved_by' => $resolved_by];
  }

  private function parseReportState(string $state): int
  {
    return match (strtolower(trim($state))) {
      '', '1', 'new' => ReportState::New->value,
      '2', 'accepted' => ReportState::Accepted->value,
      '3', 'rejected' => ReportState::Rejected->value,
      default => throw new \InvalidArgumentException(sprintf('Unknown report state "%s"', $state)),
    };
  }

  private function parseAppealState(string $state): int
  {
    return match (strtolower(trim($state))) {
      '', '1', 'pending' => AppealState::Pending->value,
      '2', 'approved' => AppealState::Approved->value,
      '3', 'rejected' => AppealState::Rejected->value,
      default => throw new \InvalidArgumentException(sprintf('Unknown appeal state "%s"', $state)),
    };
  }
}
