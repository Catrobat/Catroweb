<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Projects;

use App\Api\Services\Projects\ProjectsRequestValidator;
use App\DB\Entity\Project\Project;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\User\UserManager;
use OpenAPI\Server\Model\UpdateProjectRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(ProjectsRequestValidator::class)]
final class ProjectsRequestValidatorTest extends TestCase
{
  private ProjectsRequestValidator $validator;

  private Project $taken_slug_project;

  #[\Override]
  protected function setUp(): void
  {
    $symfony_validator = $this->createStub(ValidatorInterface::class);
    $translator = $this->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);
    $user_manager = $this->createStub(UserManager::class);
    $this->taken_slug_project = $this->createStub(Project::class);
    $project_repository = $this->createStub(ProjectRepository::class);
    $project_repository->method('findOneBy')->willReturnCallback(
      fn (array $criteria): ?Project => 'taken-slug' === $criteria['slug'] ? $this->taken_slug_project : null
    );

    $this->validator = new ProjectsRequestValidator($symfony_validator, $translator, $user_manager, $project_repository);
  }

  #[Group('unit')]
  #[DataProvider('validNameProvider')]
  public function testValidateUpdateRequestWithValidName(string $name): void
  {
    $small_gif_base64 = 'R0lGODlhAQABAIABAP///wAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
    $valid_screenshot = 'data:image/gif;base64,'.$small_gif_base64;

    $request = new UpdateProjectRequest([
      'name' => $name,
      'description' => 'Valid description',
      'credits' => '',
      'private' => false,
      'screenshot' => $valid_screenshot,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertFalse($result->hasError(), "Name '{$name}' should be valid");
  }

  public static function validNameProvider(): array
  {
    return [
      'single char' => ['a'],
      'two chars' => ['ab'],
      'three chars' => ['abc'],
      'max minus 2' => [str_pad('a', 253, 'a')],
      'max minus 1' => [str_pad('a', 254, 'a')],
      'max length' => [str_pad('a', 255, 'a')],
    ];
  }

  #[Group('unit')]
  #[DataProvider('projectTextLimits')]
  public function testProjectTextLimitsMatchEditor(string $field, int $limit): void
  {
    // The emoji takes two UTF-16 code units in the editor.
    $text = str_repeat('界', $limit - 2).'🎮';
    $request = new UpdateProjectRequest([$field => $text]);
    $this->assertFalse($this->validator->validateUpdateRequest($request, 'en')->hasError());

    $request = new UpdateProjectRequest([$field => $text.'界']);
    $this->assertArrayHasKey($field, $this->validator->validateUpdateRequest($request, 'en')->getErrors());
  }

  public static function projectTextLimits(): array
  {
    return [
      'name' => ['name', 255],
      'description' => ['description', 10_000],
      'credits' => ['credits', 3_000],
    ];
  }

  #[Group('unit')]
  #[DataProvider('blankNameProvider')]
  public function testValidateUpdateRequestWithEmptyName(string $name): void
  {
    $request = new UpdateProjectRequest([
      'name' => $name,
      'description' => 'Valid description',
      'credits' => '',
      'private' => false,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertTrue($result->hasError());
    $this->assertSame('api.project.nameEmpty', $result->getError('name'));
  }

  /**
   * @return array<string, array{string}>
   */
  public static function blankNameProvider(): array
  {
    return [
      'empty' => [''],
      'spaces' => ['   '],
      'unicode whitespace' => ["\u{00A0}\u{3000}"],
    ];
  }

  #[Group('unit')]
  public function testValidateUpdateRequestWithNameTooLong(): void
  {
    $request = new UpdateProjectRequest([
      'name' => str_pad('a', 256, 'a'),
      'description' => 'Valid description',
      'credits' => '',
      'private' => false,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertTrue($result->hasError());
    $this->assertSame('api.project.nameTooLong', $result->getError('name'));
  }

  #[Group('unit')]
  #[DataProvider('validDescriptionProvider')]
  public function testValidateUpdateRequestWithValidDescription(string $description): void
  {
    $small_gif_base64 = 'R0lGODlhAQABAIABAP///wAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
    $valid_screenshot = 'data:image/gif;base64,'.$small_gif_base64;

    $request = new UpdateProjectRequest([
      'name' => 'Valid name',
      'description' => $description,
      'credits' => '',
      'private' => false,
      'screenshot' => $valid_screenshot,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertFalse($result->hasError());
  }

  public static function validDescriptionProvider(): array
  {
    return [
      'empty' => [''],
      'single char' => ['a'],
      'max minus 1' => [str_pad('a', 9_999, 'a')],
      'max length' => [str_pad('a', 10_000, 'a')],
    ];
  }

  #[Group('unit')]
  public function testValidateUpdateRequestWithDescriptionTooLong(): void
  {
    $request = new UpdateProjectRequest([
      'name' => 'Valid name',
      'description' => str_pad('a', 10_001, 'a'),
      'credits' => '',
      'private' => false,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertTrue($result->hasError());
    $this->assertSame('api.project.descriptionTooLong', $result->getError('description'));
  }

  #[Group('unit')]
  #[DataProvider('validCreditsProvider')]
  public function testValidateUpdateRequestWithValidCredits(string $credits): void
  {
    $small_gif_base64 = 'R0lGODlhAQABAIABAP///wAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
    $valid_screenshot = 'data:image/gif;base64,'.$small_gif_base64;

    $request = new UpdateProjectRequest([
      'name' => 'Valid name',
      'description' => 'Valid description',
      'credits' => $credits,
      'private' => false,
      'screenshot' => $valid_screenshot,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertFalse($result->hasError());
  }

  public static function validCreditsProvider(): array
  {
    return [
      'empty' => [''],
      'single char' => ['a'],
      'max minus 1' => [str_pad('a', 2_999, 'a')],
      'max length' => [str_pad('a', 3_000, 'a')],
    ];
  }

  #[Group('unit')]
  public function testValidateUpdateRequestWithCreditsTooLong(): void
  {
    $request = new UpdateProjectRequest([
      'name' => 'Valid name',
      'description' => 'Valid description',
      'credits' => str_pad('a', 3_001, 'a'),
      'private' => false,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertTrue($result->hasError());
    $this->assertSame('api.project.creditsTooLong', $result->getError('credits'));
  }

  #[Group('unit')]
  public function testValidateUpdateRequestWithValidScreenshot(): void
  {
    $small_gif_base64 = 'R0lGODlhAQABAIABAP///wAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
    $screenshot = 'data:image/gif;base64,'.$small_gif_base64;

    $request = new UpdateProjectRequest([
      'name' => 'Valid name',
      'description' => 'Valid description',
      'credits' => '',
      'private' => false,
      'screenshot' => $screenshot,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertFalse($result->hasError());
  }

  #[Group('unit')]
  #[DataProvider('invalidScreenshotProvider')]
  public function testValidateUpdateRequestWithInvalidScreenshot(string $screenshot, string $description): void
  {
    $request = new UpdateProjectRequest([
      'name' => 'Valid name',
      'description' => 'Valid description',
      'credits' => '',
      'private' => false,
      'screenshot' => $screenshot,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertTrue($result->hasError(), "Screenshot should be invalid: {$description}");
    $this->assertSame('api.project.screenshotInvalid', $result->getError('screenshot'));
  }

  public static function invalidScreenshotProvider(): array
  {
    return [
      'empty string' => ['', 'empty -> invalid regex'],
      'invalid image data' => ['data:image/jpeg;base64,Q2F0cm93ZWI=', 'invalid image, valid base64'],
      'invalid base64' => ['data:image/png;base64,Catro/web', 'invalid base64, valid regex'],
      'invalid format' => ['data:video/webm;base32,invalid', 'invalid regex'],
    ];
  }

  #[Group('unit')]
  public function testValidateUpdateRequestWithAllValidFields(): void
  {
    $small_gif_base64 = 'R0lGODlhAQABAIABAP///wAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
    $valid_screenshot = 'data:image/gif;base64,'.$small_gif_base64;

    $request = new UpdateProjectRequest([
      'name' => 'My project',
      'description' => 'An amazing Catrobat project',
      'credits' => '',
      'private' => false,
      'screenshot' => $valid_screenshot,
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertFalse($result->hasError());
  }

  #[Group('unit')]
  public function testValidateUpdateRequestWithMultipleInvalidFields(): void
  {
    $request = new UpdateProjectRequest([
      'name' => '',
      'description' => str_pad('a', 10_001, 'a'),
      'credits' => str_pad('b', 3_001, 'b'),
      'private' => true,
      'screenshot' => 'invalid',
    ]);

    $result = $this->validator->validateUpdateRequest($request, 'en');
    $this->assertCount(4, $result->getErrors());
    $this->assertSame('api.project.nameEmpty', $result->getError('name'));
    $this->assertSame('api.project.descriptionTooLong', $result->getError('description'));
    $this->assertSame('api.project.creditsTooLong', $result->getError('credits'));
    $this->assertSame('api.project.screenshotInvalid', $result->getError('screenshot'));
  }

  #[Group('unit')]
  #[DataProvider('slugProvider')]
  public function testValidateSlug(string $slug, ?string $expected_error): void
  {
    $result = $this->validator->validateUpdateRequest(new UpdateProjectRequest(['slug' => $slug]), 'en', $this->createStub(Project::class));

    $this->assertSame(null === $expected_error ? [] : ['slug' => $expected_error], $result->getErrors(), "slug '{$slug}'");
  }

  public static function slugProvider(): array
  {
    return [
      'simple' => ['my-cool-game', null],
      'uppercase is normalized' => ['My-Cool-Game', null],
      'surrounding spaces are trimmed' => ['  game1 ', null],
      'min length' => ['abc', null],
      'max length' => [str_repeat('a', 50), null],
      'empty removes the slug' => ['', null],
      'too short' => ['ab', 'api.project.slugInvalid'],
      'too long' => [str_repeat('a', 51), 'api.project.slugInvalid'],
      'underscore' => ['my_game', 'api.project.slugInvalid'],
      'leading hyphen' => ['-game', 'api.project.slugInvalid'],
      'double hyphen' => ['my--game', 'api.project.slugInvalid'],
      'non ascii' => ['spiel-für-alle', 'api.project.slugInvalid'],
      'digits only' => ['12345', 'api.project.slugInvalid'],
      'uuid shaped' => ['3d49a458-4421-42e9-9fdc-804dfb6ad342', 'api.project.slugInvalid'],
      'reserved route' => ['upload', 'api.project.slugReserved'],
      'reserved word uppercase' => ['Admin', 'api.project.slugReserved'],
      'taken by another project' => ['taken-slug', 'api.project.slugTaken'],
    ];
  }

  #[Group('unit')]
  public function testOwnSlugIsNotTaken(): void
  {
    $result = $this->validator->validateUpdateRequest(new UpdateProjectRequest(['slug' => 'taken-slug']), 'en', $this->taken_slug_project);

    $this->assertFalse($result->hasError());
  }
}
