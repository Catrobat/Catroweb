<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\CommentsApi;
use App\Api\Services\AuthenticationManager;
use App\DB\Entity\Docs\DocPage;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\Comment\UserCommentRepository;
use App\Docs\DocsLibrary;
use App\Moderation\TextSanitizer;
use App\Project\ProjectManager;
use App\Studio\StudioManager;
use App\Translation\TranslationDelegate;
use App\Translation\TranslationResult;
use App\Translation\UnsupportedLanguageException;
use App\User\Notification\NotificationManager;
use Doctrine\ORM\EntityManagerInterface;
use OpenAPI\Server\Model\CommentCreateRequest;
use OpenAPI\Server\Model\CommentListResponse;
use OpenAPI\Server\Model\CommentResponse;
use OpenAPI\Server\Model\CommentTranslationResponse;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\ErrorResponseErrorDetailsInner;
use OpenAPI\Server\Model\StudioCommentCreateRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(CommentsApi::class)]
final class CommentsApiTest extends TestCase
{
  /**
   * @throws Exception
   */
  private function buildApi(
    ?AuthenticationManager $authentication_manager = null,
    ?ProjectManager $project_manager = null,
    ?UserCommentRepository $comment_repository = null,
    ?EntityManagerInterface $entity_manager = null,
    ?TranslationDelegate $translation_delegate = null,
    ?NotificationManager $notification_manager = null,
    ?RequestStack $request_stack = null,
    ?AuthorizationCheckerInterface $authorization_checker = null,
    ?RateLimiterFactory $comment_burst_limiter = null,
    ?RateLimiterFactory $comment_daily_limiter = null,
    ?TextSanitizer $text_sanitizer = null,
    ?\App\User\UserAvatarService $user_avatar_service = null,
    ?RateLimiterFactory $translation_burst_limiter = null,
    ?StudioManager $studio_manager = null,
    ?TranslatorInterface $translator = null,
    ?DocsLibrary $docs_library = null,
  ): CommentsApi {
    return new CommentsApi(
      $authentication_manager ?? $this->createLoggedInAuthenticationManager(),
      $project_manager ?? $this->createStub(ProjectManager::class),
      $comment_repository ?? $this->createStub(UserCommentRepository::class),
      $entity_manager ?? $this->createStub(EntityManagerInterface::class),
      $translation_delegate ?? $this->createStub(TranslationDelegate::class),
      $notification_manager ?? $this->createStub(NotificationManager::class),
      $request_stack ?? new RequestStack(),
      $authorization_checker ?? $this->createStub(AuthorizationCheckerInterface::class),
      $comment_burst_limiter ?? $this->createNoLimitRateLimiterFactory('phpunit_comments_burst'),
      $comment_daily_limiter ?? $this->createNoLimitRateLimiterFactory('phpunit_comments_daily'),
      $translation_burst_limiter ?? $this->createNoLimitRateLimiterFactory('phpunit_translation_burst'),
      $text_sanitizer ?? $this->createPassthroughTextSanitizer(),
      $user_avatar_service ?? $this->createStub(\App\User\UserAvatarService::class),
      $docs_library ?? $this->createStub(DocsLibrary::class),
      $this->createStub(\App\Docs\DocsCatalog::class),
      $studio_manager ?? $this->createStub(StudioManager::class),
      $translator ?? $this->createStub(TranslatorInterface::class),
    );
  }

  /** Comments are only for logged-in users, so one is signed in unless a test says otherwise. */
  private function createLoggedInAuthenticationManager(): AuthenticationManager
  {
    $stub = $this->createStub(AuthenticationManager::class);
    $stub->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    return $stub;
  }

  private function createNoLimitRateLimiterFactory(string $id): RateLimiterFactory
  {
    return new RateLimiterFactory(
      [
        'id' => $id,
        'policy' => 'no_limit',
      ],
      new InMemoryStorage(),
    );
  }

  private function createPassthroughTextSanitizer(): TextSanitizer
  {
    $stub = $this->createStub(TextSanitizer::class);
    $stub->method('sanitize')->willReturnArgument(0);
    $stub->method('sanitizeWithLocale')->willReturnArgument(0);

    return $stub;
  }

  // ==================== projectsIdCommentsGet ====================

  #[Group('unit')]
  public function testProjectIdCommentsGetReturnsNotFoundWhenProjectInvisible(): void
  {
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn(null);

    $api = $this->buildApi(project_manager: $project_manager);

    $response_code = 200;
    $response_headers = [];

    $result = $api->projectsIdCommentsGet('1', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testProjectIdCommentsGetReturnsBadRequestOnInvalidCursor(): void
  {
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($this->createStub(Project::class));

    $api = $this->buildApi(project_manager: $project_manager);

    $response_code = 200;
    $response_headers = [];

    $result = $api->projectsIdCommentsGet('1', 'en', 20, 'not-valid-base64!!', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  // ==================== projectsIdCommentsPost ====================

  #[Group('unit')]
  public function testProjectIdCommentsPostRequiresAuthentication(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);

    $api = $this->buildApi(authentication_manager: $authentication_manager);

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest();
    $request->setMessage('hello');

    $result = $api->projectsIdCommentsPost('1', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testProjectIdCommentsPostReturnsNotFoundWhenProjectInvisible(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn(null);

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      project_manager: $project_manager,
    );

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest();
    $request->setMessage('hello');

    $result = $api->projectsIdCommentsPost('1', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testProjectIdCommentsPostReturnsBadRequestOnEmptyMessage(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($this->createStub(Project::class));

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      project_manager: $project_manager,
    );

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest();
    $request->setMessage('   ');

    $result = $api->projectsIdCommentsPost('1', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testProjectIdCommentsPostDoesNotConsumeRateLimitWhenInputIsInvalid(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('getUsername')->willReturn('alice');
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);

    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('1');
    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($project);

    $burst_limiter = new RateLimiterFactory(
      ['id' => 'phpunit_comments_burst', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'],
      new InMemoryStorage(),
    );

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      project_manager: $project_manager,
      comment_burst_limiter: $burst_limiter,
    );

    $response_headers = [];
    $response_code = 200;
    $empty_request = new CommentCreateRequest();
    $empty_request->setMessage('   ');
    $api->projectsIdCommentsPost('1', $empty_request, 'en', $response_code, $response_headers);
    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);

    $response_code = 200;
    $valid_request = new CommentCreateRequest();
    $valid_request->setMessage('Valid comment');
    $api->projectsIdCommentsPost('1', $valid_request, 'en', $response_code, $response_headers);
    $this->assertSame(Response::HTTP_CREATED, $response_code);
  }

  #[Group('unit')]
  #[DataProvider('tooLongStoredMessages')]
  public function testProjectIdCommentsPostRejectsTooLongMessage(string $sent, string $sanitized): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($this->createStub(Project::class));

    $text_sanitizer = $this->createStub(TextSanitizer::class);
    $text_sanitizer->method('sanitize')->willReturnMap([[$sent, $sanitized]]);

    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->expects($this->never())->method('persist');

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      project_manager: $project_manager,
      entity_manager: $entity_manager,
      text_sanitizer: $text_sanitizer,
      translator: $translator,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->projectsIdCommentsPost('1', new CommentCreateRequest(['message' => $sent]), 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $result);
    $detail = $result->getError()?->getDetails()[0] ?? null;
    $this->assertInstanceOf(ErrorResponseErrorDetailsInner::class, $detail);
    $this->assertSame('message', $detail->getField());
    $this->assertSame('api.comment.messageTooLong', $detail->getMessage());
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function tooLongStoredMessages(): iterable
  {
    $too_long = str_repeat('a', UserComment::MAX_TEXT_LENGTH + 1);
    // An emoji counts twice, as in the maxlength of the web form
    $emoji = str_repeat('🐼', UserComment::MAX_TEXT_LENGTH / 2 + 1);
    $short = str_repeat('a', UserComment::MAX_TEXT_LENGTH - 7).' x@y.io';
    $redacted = str_repeat('a', UserComment::MAX_TEXT_LENGTH - 7).' [contact removed]';

    yield 'one character too long' => [$too_long, $too_long];
    yield 'too many emoji' => [$emoji, $emoji];
    yield 'too long once redacted' => [$short, $redacted];
  }

  #[Group('unit')]
  public function testProjectIdCommentsPostDoesNotSanitizeAMessageOverTwiceTheLimit(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($this->createStub(Project::class));

    $text_sanitizer = $this->createMock(TextSanitizer::class);
    $text_sanitizer->expects($this->never())->method('sanitize');

    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      project_manager: $project_manager,
      text_sanitizer: $text_sanitizer,
      translator: $translator,
    );

    $response_code = 200;
    $response_headers = [];
    $message = str_repeat('a', 2 * UserComment::MAX_TEXT_LENGTH + 1);

    $result = $api->projectsIdCommentsPost('1', new CommentCreateRequest(['message' => $message]), 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertInstanceOf(ErrorResponse::class, $result);
  }

  #[Group('unit')]
  public function testProjectIdCommentsPostAcceptsMessageOfMaximumLength(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($this->createStub(Project::class));

    $api = $this->buildApi(authentication_manager: $authentication_manager, project_manager: $project_manager);

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest(['message' => str_repeat('a', UserComment::MAX_TEXT_LENGTH)]);

    $api->projectsIdCommentsPost('1', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CREATED, $response_code);
  }

  /** The generated controller answers 422 for a request that breaks these constraints. */
  #[Group('unit')]
  public function testCommentRequestModelsLimitTheMessageLength(): void
  {
    $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

    foreach ([CommentCreateRequest::class, StudioCommentCreateRequest::class] as $model) {
      $longest = new $model(['message' => str_repeat('a', UserComment::MAX_TEXT_LENGTH)]);
      $too_long = new $model(['message' => str_repeat('a', UserComment::MAX_TEXT_LENGTH + 1)]);

      $this->assertCount(0, $validator->validate($longest), $model);
      $this->assertCount(1, $validator->validate($too_long), $model);
    }
  }

  #[Group('unit')]
  public function testProjectIdCommentsPostReturnsNotFoundWhenParentCommentMissing(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($this->createStub(Project::class));

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn(null);

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      project_manager: $project_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest();
    $request->setMessage('reply text');
    $request->setParentId('999');

    $result = $api->projectsIdCommentsPost('1', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testProjectIdCommentsPostReturnsBadRequestWhenParentBelongsToDifferentProject(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-1');

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($project);

    $other_project = $this->createStub(Project::class);
    $other_project->method('getId')->willReturn('project-2');

    $parent_comment = $this->createStub(UserComment::class);
    $parent_comment->method('getProject')->willReturn($other_project);

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($parent_comment);

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      project_manager: $project_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest();
    $request->setMessage('reply text');
    $request->setParentId('42');

    $result = $api->projectsIdCommentsPost('project-1', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  private function createAuthenticatedUserManager(string $user_id): AuthenticationManager
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn($user_id);

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);

    return $authentication_manager;
  }

  #[Group('unit')]
  #[DataProvider('invalidCommentParents')]
  public function testProjectIdCommentsPostRejectsInvalidParent(
    bool $exists,
    bool $is_deleted,
    bool $auto_hidden,
    string $parent_project_id,
    ?string $grandparent_id,
    int $expected_code,
  ): void {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-1');

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($project);

    $parent_comment = null;
    if ($exists) {
      $target_project = $this->createStub(Project::class);
      $target_project->method('getId')->willReturn($parent_project_id);

      $parent_author = $this->createStub(User::class);
      $parent_author->method('getId')->willReturn('user-2');

      $parent_comment = $this->createStub(UserComment::class);
      $parent_comment->method('getProject')->willReturn($target_project);
      $parent_comment->method('getUser')->willReturn($parent_author);
      $parent_comment->method('getIsDeleted')->willReturn($is_deleted);
      $parent_comment->method('getAutoHidden')->willReturn($auto_hidden);
      $parent_comment->method('getParentId')->willReturn($grandparent_id);
    }

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($parent_comment);

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->expects($this->never())->method('persist');

    $api = $this->buildApi(
      authentication_manager: $this->createAuthenticatedUserManager('user-1'),
      project_manager: $project_manager,
      comment_repository: $comment_repository,
      entity_manager: $entity_manager,
    );

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest(['message' => 'reply text', 'parent_id' => '42']);

    $result = $api->projectsIdCommentsPost('project-1', $request, 'en', $response_code, $response_headers);

    $this->assertSame($expected_code, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  #[DataProvider('invalidCommentParents')]
  public function testDocsPagesPathCommentsPostRejectsInvalidParent(
    bool $exists,
    bool $is_deleted,
    bool $auto_hidden,
    string $parent_target_id,
    ?string $grandparent_id,
    int $expected_code,
  ): void {
    $docs_library = $this->createStub(DocsLibrary::class);
    $docs_library->method('page')->willReturn(new DocPage(DocPage::GUIDE, 'tutorials/jump', 'en', 'tutorials/jump.md'));

    $parent_comment = null;
    if ($exists) {
      $parent_author = $this->createStub(User::class);
      $parent_author->method('getId')->willReturn('user-2');

      $parent_comment = new UserComment()
        ->setDocPath('project-1' === $parent_target_id ? 'tutorials/jump' : 'index')
        ->setUser($parent_author)
        ->setIsDeleted($is_deleted)
        ->setAutoHidden($auto_hidden)
        ->setParentId($grandparent_id)
      ;
    }

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($parent_comment);

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->expects($this->never())->method('persist');

    $api = $this->buildApi(
      authentication_manager: $this->createAuthenticatedUserManager('user-1'),
      comment_repository: $comment_repository,
      entity_manager: $entity_manager,
      docs_library: $docs_library,
    );

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest(['message' => 'reply text', 'parent_id' => '42']);

    $result = $api->docsPagesPathCommentsPost('tutorials/jump', $request, 'en', $response_code, $response_headers);

    $this->assertSame($expected_code, $response_code);
    $this->assertNull($result);
  }

  /**
   * @return iterable<string, array{bool, bool, bool, string, ?string, int}>
   */
  public static function invalidCommentParents(): iterable
  {
    yield 'missing' => [false, false, false, 'project-1', null, Response::HTTP_NOT_FOUND];
    yield 'deleted' => [true, true, false, 'project-1', null, Response::HTTP_NOT_FOUND];
    yield 'deleted on other target' => [true, true, false, 'project-2', null, Response::HTTP_NOT_FOUND];
    yield 'hidden' => [true, false, true, 'project-1', null, Response::HTTP_NOT_FOUND];
    yield 'different target' => [true, false, false, 'project-2', null, Response::HTTP_BAD_REQUEST];
    yield 'already a reply' => [true, false, false, 'project-1', 'top-comment', Response::HTTP_BAD_REQUEST];
  }

  #[Group('unit')]
  public function testProjectIdCommentsPostTreatsEmptyParentIdAsTopLevelComment(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-1');

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($project);

    $comment_repository = $this->createMock(UserCommentRepository::class);
    $comment_repository->expects($this->never())->method('findOneBy');

    $api = $this->buildApi(
      project_manager: $project_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 200;
    $response_headers = [];
    $request = new CommentCreateRequest(['message' => 'top-level comment', 'parent_id' => '']);

    $result = $api->projectsIdCommentsPost('project-1', $request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CREATED, $response_code);
    $this->assertInstanceOf(CommentResponse::class, $result);
    $this->assertNull($result->getParentId());
  }

  // ==================== commentsIdDelete ====================

  #[Group('unit')]
  public function testCommentsIdDeleteRejectsInvalidId(): void
  {
    $api = $this->buildApi();

    $response_code = 200;
    $response_headers = [];

    $api->commentsIdDelete('', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
  }

  #[Group('unit')]
  public function testCommentsIdDeleteRequiresAuthentication(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);

    $api = $this->buildApi(authentication_manager: $authentication_manager);

    $response_code = 200;
    $response_headers = [];

    $api->commentsIdDelete('1', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
  }

  #[Group('unit')]
  public function testCommentsIdDeleteReturnsNotFoundForMissingComment(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn(null);

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 200;
    $response_headers = [];

    $api->commentsIdDelete('1', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
  }

  #[Group('unit')]
  public function testCommentsIdDeleteReturnsBadRequestWhenAlreadyDeleted(): void
  {
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $comment = $this->createStub(UserComment::class);
    $comment->method('getIsDeleted')->willReturn(true);

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 200;
    $response_headers = [];

    $api->commentsIdDelete('1', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
  }

  #[Group('unit')]
  public function testCommentsIdDeleteReturnsNoContentWhenOwnerDeletes(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);

    $comment_user = $this->createStub(User::class);
    $comment_user->method('getId')->willReturn('user-1');

    $comment = $this->createStub(UserComment::class);
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getUser')->willReturn($comment_user);

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $api = $this->buildApi(
      authentication_manager: $authentication_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 200;
    $response_headers = [];

    $api->commentsIdDelete('1', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NO_CONTENT, $response_code);
  }

  // ==================== commentsIdRepliesGet ====================

  #[Group('unit')]
  public function testCommentsIdRepliesGetReturnsNotFoundForMissingComment(): void
  {
    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn(null);

    $api = $this->buildApi(comment_repository: $comment_repository);

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdRepliesGet('1', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdRepliesGetReturnsNotFoundWhenProjectNotVisible(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-1');

    $comment = $this->createStub(UserComment::class);
    $comment->method('getProject')->willReturn($project);

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn(null);

    $api = $this->buildApi(
      project_manager: $project_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdRepliesGet('1', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdRepliesGetReturnsBadRequestOnInvalidCursor(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-1');

    $comment = $this->createStub(UserComment::class);
    $comment->method('getProject')->willReturn($project);

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($project);

    $api = $this->buildApi(
      project_manager: $project_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdRepliesGet('1', 'en', 20, 'not-valid-base64!!', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdRepliesGetReturnsNotFoundForPrivateStudioWhenNotMember(): void
  {
    $studio = $this->createStub(Studio::class);
    $studio->method('getAutoHidden')->willReturn(false);
    $studio->method('isIsEnabled')->willReturn(true);
    $studio->method('isIsPublic')->willReturn(false);

    $comment = $this->createStub(UserComment::class);
    $comment->method('getStudio')->willReturn($studio);

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('findStudioUser')->willReturn(null);

    $api = $this->buildApi(
      authentication_manager: $auth_manager,
      comment_repository: $comment_repository,
      studio_manager: $studio_manager,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdRepliesGet('1', 'en', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentListsAreEmptyForGuests(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-1');

    $comment = $this->createStub(UserComment::class);
    $comment->method('getProject')->willReturn($project);

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);
    $page = ['comments' => [['id' => 'comment-1', 'text' => 'secret']], 'has_more' => true];
    $comment_repository->method('getProjectCommentsPageData')->willReturn($page);
    $comment_repository->method('getCommentRepliesPageData')->willReturn($page);

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($project);

    $api = $this->buildApi(
      authentication_manager: $this->createStub(AuthenticationManager::class),
      project_manager: $project_manager,
      comment_repository: $comment_repository,
    );

    $response_code = 0;
    $response_headers = [];

    $results = [
      $api->projectsIdCommentsGet('1', 'en', 20, null, $response_code, $response_headers),
      $api->commentsIdRepliesGet('1', 'en', 20, null, $response_code, $response_headers),
    ];

    foreach ($results as $result) {
      $this->assertInstanceOf(CommentListResponse::class, $result);
      $this->assertSame([], $result->getData());
      $this->assertFalse($result->isHasMore());
      $this->assertNull($result->getNextCursor());
    }
  }

  // ==================== commentsIdTranslationGet ====================

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsNotFoundForGuests(): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getDocPath')->willReturn('bricks/test');
    $comment->method('getText')->willReturn('secret');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $translation_delegate = $this->createMock(TranslationDelegate::class);
    $translation_delegate->expects($this->never())->method('translate');

    $api = $this->buildApi(
      authentication_manager: $this->createStub(AuthenticationManager::class),
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  #[TestWith(['"%s"'], 'as sent by the API')]
  #[TestWith(['W/"%s"'], 'made weak by nginx on compression')]
  #[TestWith(['"other", W/"%s"'], 'one of several')]
  public function testCommentsIdTranslationGetReturnsNotModifiedOnMatchingEtag(string $if_none_match): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-1');

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn($project);

    $comment = $this->createStub(UserComment::class);
    $comment->method('getProject')->willReturn($project);
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('test');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $etag_value = md5('test').'autofr';
    $request = Request::create('/api/comments/1/translation', 'GET', [], [], [], [
      'HTTP_IF_NONE_MATCH' => sprintf($if_none_match, $etag_value),
    ]);
    $request_stack = new RequestStack();
    $request_stack->push($request);

    $api = $this->buildApi(
      project_manager: $project_manager,
      comment_repository: $comment_repository,
      request_stack: $request_stack,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_MODIFIED, $response_code);
    $this->assertNull($result);
    $this->assertSame('"'.$etag_value.'"', $response_headers['ETag']);
  }

  #[Group('unit')]
  #[TestWith(['"098f6bcd4621d373cade4e832627b4f6defr"'], 'ETag of another source language')]
  #[TestWith(['*'], 'any ETag')]
  public function testCommentsIdTranslationGetIncludesSourceLanguageInEtag(string $if_none_match): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getDocPath')->willReturn('bricks/test');
    $comment->method('getText')->willReturn('test');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $translation_result = new TranslationResult();
    $translation_result->translation = 'essai';
    $translation_result->detected_source_language = 'en';

    $translation_delegate = $this->createMock(TranslationDelegate::class);
    $translation_delegate->expects($this->once())->method('translate')->willReturn($translation_result);

    $request = Request::create('/api/comments/1/translation', 'GET', [], [], [], [
      'HTTP_IF_NONE_MATCH' => $if_none_match,
    ]);
    $request_stack = new RequestStack();
    $request_stack->push($request);

    $api = $this->buildApi(
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
      request_stack: $request_stack,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(CommentTranslationResponse::class, $result);
    $this->assertSame('"'.md5('test').'enfr"', $response_headers['ETag']);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsNotFoundForMissingComment(): void
  {
    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn(null);

    $api = $this->buildApi(comment_repository: $comment_repository);

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsNotFoundWhenProjectNotVisible(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('project-private');

    $comment = $this->createStub(UserComment::class);
    $comment->method('getProject')->willReturn($project);
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('secret');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $project_manager = $this->createStub(ProjectManager::class);
    $project_manager->method('findProjectIfVisibleToCurrentUser')->willReturn(null);

    $translation_delegate = $this->createMock(TranslationDelegate::class);
    $translation_delegate->expects($this->never())->method('translate');

    $api = $this->buildApi(
      project_manager: $project_manager,
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsNotFoundWhenStudioHidden(): void
  {
    $studio = $this->createStub(Studio::class);
    $studio->method('getAutoHidden')->willReturn(true);
    $studio->method('isIsEnabled')->willReturn(true);

    $comment = $this->createStub(UserComment::class);
    $comment->method('getStudio')->willReturn($studio);
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('hidden studio comment');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $translation_delegate = $this->createMock(TranslationDelegate::class);
    $translation_delegate->expects($this->never())->method('translate');

    $api = $this->buildApi(
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsNotFoundForPrivateStudioWhenNotActiveMember(): void
  {
    $studio = $this->createStub(Studio::class);
    $studio->method('getAutoHidden')->willReturn(false);
    $studio->method('isIsEnabled')->willReturn(true);
    $studio->method('isIsPublic')->willReturn(false);

    $comment = $this->createStub(UserComment::class);
    $comment->method('getStudio')->willReturn($studio);
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('private studio comment');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $bannedMember = $this->createStub(StudioUser::class);
    $bannedMember->method('isActive')->willReturn(false);

    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('findStudioUser')->willReturn($bannedMember);

    $translation_delegate = $this->createMock(TranslationDelegate::class);
    $translation_delegate->expects($this->never())->method('translate');

    $api = $this->buildApi(
      authentication_manager: $auth_manager,
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
      studio_manager: $studio_manager,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetAllowsPrivateStudioActiveMember(): void
  {
    $studio = $this->createStub(Studio::class);
    $studio->method('getAutoHidden')->willReturn(false);
    $studio->method('isIsEnabled')->willReturn(true);
    $studio->method('isIsPublic')->willReturn(false);

    $comment = $this->createStub(UserComment::class);
    $comment->method('getStudio')->willReturn($studio);
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('hello');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($this->createStub(User::class));

    $activeMember = $this->createStub(StudioUser::class);
    $activeMember->method('isActive')->willReturn(true);

    $studio_manager = $this->createStub(StudioManager::class);
    $studio_manager->method('findStudioUser')->willReturn($activeMember);

    $translation_result = new TranslationResult();
    $translation_result->translation = 'bonjour';
    $translation_result->detected_source_language = 'en';

    $translation_delegate = $this->createStub(TranslationDelegate::class);
    $translation_delegate->method('translate')->willReturn($translation_result);

    $api = $this->buildApi(
      authentication_manager: $auth_manager,
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
      studio_manager: $studio_manager,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(CommentTranslationResponse::class, $result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsBadRequestForDeletedComment(): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getDocPath')->willReturn('docs/example');
    $comment->method('getIsDeleted')->willReturn(true);
    $comment->method('getText')->willReturn('text');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $api = $this->buildApi(comment_repository: $comment_repository);

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsUnprocessableWhenSourceEqualsTarget(): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getDocPath')->willReturn('docs/example');
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('text');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $api = $this->buildApi(comment_repository: $comment_repository);

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'de', 'en', 'de', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsBadRequestOnInvalidLanguage(): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getDocPath')->willReturn('docs/example');
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('text');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $translation_delegate = $this->createStub(TranslationDelegate::class);
    $translation_delegate->method('translate')->willThrowException(new \InvalidArgumentException('invalid language'));

    $api = $this->buildApi(
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'xx', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsServiceUnavailableWhenTranslationFails(): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getDocPath')->willReturn('docs/example');
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('text');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $translation_delegate = $this->createStub(TranslationDelegate::class);
    $translation_delegate->method('translate')->willReturn(null);

    $api = $this->buildApi(
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsUnprocessableForUnsupportedLanguage(): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getDocPath')->willReturn('docs/example');
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('text');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $translation_delegate = $this->createStub(TranslationDelegate::class);
    $translation_delegate->method('translate')->willThrowException(new UnsupportedLanguageException('kk is not supported'));

    $api = $this->buildApi(
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('1', 'kk', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetIsRateLimitedPerIp(): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getDocPath')->willReturn('docs/example');
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('text');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $translation_result = new TranslationResult();
    $translation_result->translation = 'texte';
    $translation_delegate = $this->createMock(TranslationDelegate::class);
    $translation_delegate->expects($this->once())->method('translate')->willReturn($translation_result);

    $request_stack = new RequestStack();
    $request_stack->push(Request::create('/api/comments/1/translation'));

    $api = $this->buildApi(
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
      request_stack: $request_stack,
      translation_burst_limiter: new RateLimiterFactory(
        ['id' => 'phpunit_translation_limited', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'],
        new InMemoryStorage(),
      ),
    );

    $response_code = 200;
    $response_headers = [];
    $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);
    $this->assertSame(Response::HTTP_OK, $response_code);

    // The second request never reaches LibreTranslate.
    $result = $api->commentsIdTranslationGet('1', 'fr', 'en', null, $response_code, $response_headers);
    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testCommentsIdTranslationGetReturnsTranslationResponse(): void
  {
    $comment = $this->createStub(UserComment::class);
    $comment->method('getId')->willReturn('00000000-0000-0000-0000-000000000042');
    $comment->method('getDocPath')->willReturn('docs/example');
    $comment->method('getIsDeleted')->willReturn(false);
    $comment->method('getText')->willReturn('hello');

    $comment_repository = $this->createStub(UserCommentRepository::class);
    $comment_repository->method('findOneBy')->willReturn($comment);

    $translation_result = new TranslationResult();
    $translation_result->translation = 'bonjour';
    $translation_result->detected_source_language = 'en';

    $translation_delegate = $this->createStub(TranslationDelegate::class);
    $translation_delegate->method('translate')->willReturn($translation_result);

    $api = $this->buildApi(
      comment_repository: $comment_repository,
      translation_delegate: $translation_delegate,
    );

    $response_code = 200;
    $response_headers = [];

    $result = $api->commentsIdTranslationGet('42', 'fr', 'en', null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(CommentTranslationResponse::class, $result);
    $this->assertSame('bonjour', $result->getTranslation());
    $this->assertSame('fr', $result->getTargetLanguage());
    $this->assertSame('en', $result->getSourceLanguage());
    $this->assertSame('libretranslate', $result->getProvider());
  }
}
