<?php

declare(strict_types=1);

namespace App\System\Testing\Behat\Context;

use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Remix\ProjectRemixBackwardRelation;
use App\DB\Entity\Project\Remix\ProjectRemixRelation;
use App\DB\Entity\Project\Scratch\ScratchProjectRemixRelation;
use App\DB\Entity\Project\Special\FeaturedProject;
use App\DB\Entity\User\User;
use App\DB\Generator\MyUuidGenerator;
use App\Docs\DocsCatalog;
use App\System\Testing\Behat\ContextTrait;
use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\AfterStepScope;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Behat\Tester\Exception\PendingException;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use FriendsOfBehat\SymfonyExtension\Context\Environment\InitializedSymfonyExtensionEnvironment;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTEncodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTManager;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Intl\Locales;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Class ApiContext.
 *
 * Basic request/response handling.
 *
 * USAGE for sending a request:
 *
 * 1) Fill required fields. Those are cleared at the beginning of a new Scenario. Use $this->clearRequest() if needed additionally.
 *     - $this->uri
 *     - $this->$request_headers
 *     - $this->$request_parameters
 *     - $this->request_files
 *     - $this->request_content
 *
 * 2) Call methods
 *     - $this->iRequest() to send the request with the above parameters
 *     - $this->iRequestWith(string $method, string $uri) to send a request with the above parameters and the specified
 *        $method and uri.
 *
 * 3) Retrieve the response by using $this->getKernelBrowser()->getResponse().
 */
class ApiContext implements Context
{
  use ContextTrait;

  /**
   * Name of the user which is used for the next requests.
   */
  private ?string $username = null;
  private DataFixturesContext $dataFixturesContext;

  private array $request_parameters;

  private array $request_files;

  private array $request_headers;

  private ?string $request_content = null;

  private string $saved_upload_id = '';

  private ?KernelBrowser $kernel_browser = null;

  private ?string $saved_cursor = null;

  private ?string $stored_project_id = null;

  // to df ->function
  private array $checked_catrobat_remix_forward_ancestor_relations;

  private array $checked_catrobat_remix_forward_descendant_relations;

  private array $checked_catrobat_remix_backward_relations;

  /**
   * @var string[]
   */
  private array $default_project_structure = [
    'id',
    'name',
    'author',
    'views',
    'downloads',
    'flavor',
    'uploaded_string',
    'screenshot',
    'project_url',
    'tags',
    'description',
    'version',
    'uploaded_at',
    'download_url',
    'filesize',
    'not_for_kids',
  ];

  /**
   * @var string[]
   */
  private array $full_project_structure = ['id', 'name', 'author', 'author_id', 'description', 'credits', 'version', 'views',
    'downloads', 'reactions', 'comments', 'private', 'flavor', 'tags', 'extensions', 'uploaded_at', 'uploaded_string',
    'screenshot', 'project_url', 'download_url', 'filesize', 'not_for_kids',
    'retention_days', 'retention_expiry', ];

  /**
   * @var string[]
   */
  private array $default_user_structure = ['id', 'username'];

  /**
   * @var string[]
   */
  private array $full_user_structure = ['id', 'username', 'avatar', 'about', 'currently_working_on', 'projects', 'followers', 'following', 'is_verified', 'scratch_username', 'is_followed_by_viewer'];

  /**
   * @var string[]
   */
  private array $default_user_structure_extended = ['id', 'username', 'email'];

  /**
   * @var string[]
   */
  private array $default_featured_project_structure = ['id', 'project_id', 'project_url', 'url', 'name', 'author', 'featured_image'];

  /**
   * @var string[]
   */
  private array $default_media_file_structure = ['id', 'name'];

  /**
   * @var string[]
   */
  private array $survey_structure = ['url'];

  private array $new_uploaded_projects = [];

  /**
   * @throws \Exception
   */
  public function getKernelBrowser(): KernelBrowser
  {
    if (!$this->kernel_browser instanceof KernelBrowser) {
      $service = $this->getSymfonyService('test.client');
      if (!$service instanceof KernelBrowser) {
        throw new \Exception("Can't get KernelBrowser");
      }
      $this->kernel_browser = $service;
    }

    return $this->kernel_browser;
  }

  #[\Behat\Step\Then('the authentication cookies should hold a rotated session replacing :old_refresh')]
  public function authenticationCookiesShouldHoldARotatedSession(string $old_refresh): void
  {
    $jar = $this->getKernelBrowser()->getCookieJar();
    $refresh = $jar->get('REFRESH_TOKEN');
    $bearer = $jar->get('BEARER');
    Assert::assertNotNull($refresh);
    Assert::assertNotNull($bearer);
    Assert::assertNotSame($old_refresh, $refresh->getValue());
    Assert::assertNotEmpty($bearer->getValue());
    Assert::assertNotNull($this->getManager()->getRepository(\App\DB\Entity\RefreshToken::class)->findOneBy(['refreshToken' => $refresh->getValue()]));
    $this->getJwtManager()->parse($bearer->getValue());
  }

  #[\Behat\Step\Given('I set authentication cookie :name to :value')]
  public function iSetAuthenticationCookie(string $name, string $value): void
  {
    Assert::assertContains($name, ['BEARER', 'REFRESH_TOKEN']);
    $service = $this->getSymfonyService(\App\Security\Authentication\CookieService::class);
    Assert::assertInstanceOf(\App\Security\Authentication\CookieService::class, $service);
    $cookie = 'BEARER' === $name ? $service->createBearerTokenCookie($value) : $service->createRefreshTokenCookie($value);
    $host = $this->getKernelBrowser()->getServerParameter('HTTP_HOST', 'localhost');
    Assert::assertIsString($host);
    // A hostless synthetic jar cookie is a different cookie from a host-scoped response cookie.
    $uri = ($cookie->isSecure() ? 'https://' : 'http://').$host.'/';
    $this->getKernelBrowser()->getCookieJar()->set(Cookie::fromString((string) $cookie, $uri));
  }

  #[\Behat\Step\Then('the API authentication cookies should be cleared')]
  public function apiAuthenticationCookiesShouldBeCleared(): void
  {
    $service = $this->getSymfonyService(\App\Security\Authentication\CookieService::class);
    Assert::assertInstanceOf(\App\Security\Authentication\CookieService::class, $service);
    $client = $this->getKernelBrowser();
    $actual_cookies = $client->getResponse()->headers->getCookies();
    foreach ($service->createClearedAuthenticationCookies() as $expected) {
      $matching = array_values(array_filter($actual_cookies, static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): bool => $cookie->getName() === $expected->getName()));
      Assert::assertCount(1, $matching);
      $actual = $matching[0];
      Assert::assertSame($expected->getPath(), $actual->getPath());
      Assert::assertSame($expected->getDomain(), $actual->getDomain());
      // Symfony serializes an empty clearing value as the expired sentinel "deleted".
      Assert::assertContains($actual->getValue(), ['', 'deleted', null]);
      Assert::assertLessThan(time(), $actual->getExpiresTime());
      Assert::assertSame(0, $actual->getMaxAge());
      Assert::assertTrue($actual->isHttpOnly());
      Assert::assertSame($expected->isSecure(), $actual->isSecure());
      Assert::assertSame($expected->getSameSite(), $actual->getSameSite());
      Assert::assertNull($client->getCookieJar()->get($expected->getName(), $expected->getPath(), $client->getRequest()->getHost()));
    }
  }

  private function getResponseContent(): string
  {
    $content = $this->getKernelBrowser()->getResponse()->getContent();

    return false === $content ? '' : $content;
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Hook
  // -------------------------------------------------------------------------------------------------------------------
  /**
   * @throws \Exception
   */
  #[\Behat\Hook\BeforeScenario]
  public function followRedirects(): void
  {
    $this->getKernelBrowser()->followRedirects();
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Hook\BeforeScenario]
  public function generateSessionCookie(): void
  {
    $client = $this->getKernelBrowser();

    /** @var \Symfony\Component\HttpFoundation\Session\SessionFactoryInterface $sessionFactory */
    $sessionFactory = $this->getKernelBrowser()
      ->getContainer()
      ->get('session.factory')
    ;
    $session = $sessionFactory->createSession();

    $cookie = new Cookie($session->getName(), $session->getId());
    $client->getCookieJar()->set($cookie);
  }

  #[\Behat\Hook\BeforeScenario]
  public function clearRequest(): void
  {
    $this->request_parameters = [];
    $this->request_files = [];
    $this->request_headers = [];
    $this->request_content = null;
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Hook\BeforeScenario]
  public function gatherContexts(BeforeScenarioScope $scope): void
  {
    /** @var InitializedSymfonyExtensionEnvironment $environment */
    $environment = $scope->getEnvironment();
    $this->dataFixturesContext = $this->getDataFixturesContext($environment);
  }

  /**
   * @throws \Exception
   */
  protected function getDataFixturesContext(InitializedSymfonyExtensionEnvironment $environment): DataFixturesContext
  {
    return $environment->getContext(DataFixturesContext::class);
  }

  /**
   * Sends a request. The following fields:
   *   $this->request_parameters
   *   $this->request_files
   *   $this->request_headers
   *   $this->request_content
   * are automatically added to the request.
   *
   * Get the response from $this->getKernelBrowser()->getResponse()
   *
   * @param string $method The desired HTTP method
   * @param string $uri    The requested URI
   *
   * @throws \Exception
   */
  #[\Behat\Step\When('/^I request "([^"]*)" "([^"]*)"$/')]
  #[\Behat\Step\When('/^I :method :url with these parameters$/')]
  public function iRequestWith(string $method, string $uri): void
  {
    $this->getKernelBrowser()->request(
      $method,
      $uri,
      $this->request_parameters,
      $this->request_files,
      $this->request_headers,
      $this->request_content ?? ''
    );
  }

  /**
   * Sends a GET request. The following fields:
   *   $this->uri
   *   $this->request_parameters
   *   $this->request_headers
   *   $this->request_content
   * are automatically added to the request.
   *
   * Get the response from $this->getKernelBrowser()->getResponse()
   *
   * @throws \Exception
   */
  #[\Behat\Step\When('/^I GET "([^"]*)"$/')]
  #[\Behat\Step\When('I GET :url with these parameters')]
  #[\Behat\Step\When('/^I GET from the api "([^"]*)"$/')]
  #[\Behat\Step\When('/^I get the recent projects with "([^"]*)"$/')]
  #[\Behat\Step\When('/^I get the most viewed projects with "([^"]*)"$/')]
  #[\Behat\Step\When('/^I download "([^"]*)"$/')]
  #[\Behat\Step\When('/^I get the most downloaded projects with "([^"]*)"$/')]
  #[\Behat\Step\When('/^I GET the tag list from "([^"]*)" with these parameters$/')]
  public function iGetFrom(string $url): void
  {
    $this->iRequestWith('GET', $url);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\When('/^I POST "([^"]*)"$/')]
  public function iPostTo(string $url): void
  {
    $this->iRequestWith('POST', $url);
  }

  /**
   * Posts an admin action with the CSRF token of the admin page that was requested last.
   */
  #[\Behat\Step\When('/^I submit the admin action "([^"]*)"$/')]
  public function iSubmitTheAdminAction(string $url): void
  {
    $token = $this->getKernelBrowser()->getCrawler()->filter('input[name="_sonata_csrf_token"]')->attr('value');
    $this->getKernelBrowser()->request('POST', $url, ['_sonata_csrf_token' => $token]);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\When('/^I DELETE "([^"]*)"$/')]
  public function iDeleteFrom(string $url): void
  {
    $this->iRequestWith('DELETE', $url);
  }

  #[\Behat\Step\Given('/^I am "([^"]*)"$/')]
  public function iAm(string $username): void
  {
    $this->username = $username;
  }

  #[\Behat\Step\When('I upload a valid Catrobat project')]
  #[\Behat\Step\When('I upload a valid Catrobat project with the same name')]
  public function iUploadAValidCatrobatProject(): void
  {
    $this->uploadProject($this->FIXTURES_DIR.'test.catrobat');
  }

  #[\Behat\Step\Given('I save the upload id from the response')]
  public function iSaveTheUploadIdFromTheResponse(): void
  {
    $this->saved_upload_id = (string) json_decode($this->getResponseContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
  }

  #[\Behat\Step\When('I complete the saved upload')]
  public function iCompleteTheSavedUpload(): void
  {
    $this->request_content = null;
    $this->iRequestWith('POST', '/api/projects/uploads/'.$this->saved_upload_id.'/complete');
  }

  /**
   * The resumable upload: start it, send every chunk, then complete it. The last response is the completion's.
   */
  #[\Behat\Step\When('I upload a valid Catrobat project in chunks')]
  public function iUploadAValidCatrobatProjectInChunks(): void
  {
    $path = $this->FIXTURES_DIR.'test.catrobat';
    $user = null !== $this->username
      ? $this->getUserManager()->findUserByUsername($this->username)
      : $this->getUserDataFixtures()->getDefaultUser();
    Assert::assertInstanceOf(User::class, $user);
    $this->iUseAValidJwtBearerTokenFor((string) $user->getUsername());
    $auth = $this->request_headers;

    $this->request_headers = $auth + ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    $this->request_content = json_encode(['file_size' => filesize($path), 'checksum' => md5_file($path)], JSON_THROW_ON_ERROR);
    $this->iRequestWith('POST', '/api/projects/uploads');
    Assert::assertSame(201, $this->getKernelBrowser()->getResponse()->getStatusCode(), $this->getResponseContent());
    $upload = json_decode($this->getResponseContent(), true, 512, JSON_THROW_ON_ERROR);
    $this->saved_upload_id = (string) $upload['id'];

    $content = (string) file_get_contents($path);
    $this->request_content = null;
    for ($index = 0; $index < $upload['total_chunks']; ++$index) {
      $bytes = substr($content, $index * $upload['chunk_size'], $upload['chunk_size']);
      $chunk_path = (string) tempnam(sys_get_temp_dir(), 'behat-chunk');
      file_put_contents($chunk_path, $bytes);
      $this->request_headers = $auth + ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_ACCEPT' => 'application/json'];
      $this->request_files = ['chunk' => new UploadedFile($chunk_path, 'chunk', null, null, true)];
      $this->request_parameters = ['checksum' => md5($bytes)];
      $this->iRequestWith('POST', '/api/projects/uploads/'.$upload['id'].'/chunks/'.$index);
      Assert::assertSame(204, $this->getKernelBrowser()->getResponse()->getStatusCode(), $this->getResponseContent());
    }

    $this->request_files = [];
    $this->request_parameters = [];
    $this->request_headers = $auth + ['HTTP_ACCEPT' => 'application/json'];
    $this->iRequestWith('POST', '/api/projects/uploads/'.$upload['id'].'/complete');
  }

  #[\Behat\Step\When('I upload a valid Catrobat project, setting the project_id parameter to the id of the last uploaded project')]
  public function iUploadAValidCatrobatProjectWithProjectId(): void
  {
    $project_id = $this->getIDOfLastUploadedProject();
    $this->stored_project_id = $project_id;
    $this->request_parameters['project_id'] = $project_id;
    $this->uploadProject($this->FIXTURES_DIR.'test.catrobat');
  }

  #[\Behat\Step\Then('the response should have the same project id as the first upload')]
  public function theResponseShouldHaveSameProjectId(): void
  {
    $current_id = $this->getIDOfLastUploadedProject();
    Assert::assertSame($this->stored_project_id, $current_id);
  }

  /**
   * @param string $username The name of the user who initiates the upload
   */
  #[\Behat\Step\When('user :username uploads a valid Catrobat project')]
  public function userUploadsAValidCatrobatProject(string $username): void
  {
    /** @var User|null $user */
    $user = $this->getUserManager()->findUserByUsername($username);
    $this->uploadProject($this->FIXTURES_DIR.'test.catrobat', $user);
  }

  /**
   * @throws \Exception
   * @throws \Exception
   * @throws \JsonException
   * @throws \JsonException
   */
  #[\Behat\Step\When('/^I POST login with user "([^"]*)" and password "([^"]*)"$/')]
  public function iPostLoginUserWithPassword(string $uname, string $pwd): void
  {
    $this->request_content = $this->getAuthenticationRequestBody($uname, $pwd);
    $this->iRequestWith('POST', '/api/authentication');
    $response = json_decode($this->getResponseContent(), null, 512, JSON_THROW_ON_ERROR);
    $bearer_cookie = new Cookie('BEARER', $response->{'token'});
    $refresh_cookie = new Cookie('REFRESH_TOKEN', $response->{'refresh_token'});
    $cookieJar = $this->getKernelBrowser()->getCookieJar();
    $cookieJar->set($bearer_cookie);
    $cookieJar->set($refresh_cookie);
  }

  /**
   * @throws \Exception
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I should receive an application file$/')]
  public function iShouldReceiveAnApplicationFile(): void
  {
    $content_type = $this->getKernelBrowser()->getResponse()->headers->get('Content-Type');
    $code = $this->getKernelBrowser()->getResponse()->getStatusCode();
    Assert::assertEquals(200, $code);
    Assert::assertEquals('application/zip', $content_type);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should be a remix root')]
  public function theUploadedProjectShouldBeARemixRoot(): void
  {
    $this->theProjectShouldBeARemixRoot($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should exist in the database')]
  public function theUploadedProjectShouldExistInTheDatabase(): void
  {
    // Trying to find the id of the last uploaded project in the database
    $uploaded_project = $this->getManager()->getRepository(Project::class)->findOneBy([
      'id' => $this->getIDOfLastUploadedProject(),
    ]);

    Assert::assertNotNull($uploaded_project);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response status code should be "([^"]*)"$/')]
  public function theResponseStatusCodeShouldBe(string $status_code): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    Assert::assertEquals(
      $status_code, $response->getStatusCode(),
      'Response contains invalid status code "'.$response->getStatusCode().'"'
    );
  }

  /**
   * Every brick of the catalog (tests/TestData/CodeExport/catalog.json): its page and its API answer exist, and all of
   * Catroid's strings in them are filled in, none left as a marker or as its bare name.
   */
  #[\Behat\Step\Then('every brick of the docs catalog has a page in :locale')]
  public function everyBrickOfTheDocsCatalogHasAPageIn(string $locale): void
  {
    $catalog = $this->getSymfonyService(DocsCatalog::class);
    Assert::assertInstanceOf(DocsCatalog::class, $catalog);
    $types = $catalog->types();
    Assert::assertGreaterThan(20, \count($types));
    foreach ($types as $type) {
      foreach (['/app/docs/reference/bricks/', '/api/docs/reference/bricks/'] as $prefix) {
        $uri = $prefix.$type.'?locale='.$locale;
        $this->iRequestWith('GET', $uri);
        $response = $this->getKernelBrowser()->getResponse();
        Assert::assertSame(200, $response->getStatusCode(), $uri);
        Assert::assertDoesNotMatchRegularExpression('/[\x01\x02\x1f]|\\\u000[12]|\\\u001f/', (string) $response->getContent(), $uri.' shows a string marker');
      }
      $brick = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
      $shown = json_encode([$brick['title'], $brick['brick']['parts'], $brick['brick']['sections'] ?? [], array_column($brick['categories'], 'name')], JSON_THROW_ON_ERROR);
      Assert::assertDoesNotMatchRegularExpression('/\b(brick|category|formula_editor)_[a-z0-9_]+/', $shown, $type.' shows the name of a string instead of its text');
    }
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response Location header should be "([^"]*)"$/')]
  public function theResponseLocationHeaderShouldBe(string $expected_url): void
  {
    $location_header = $this->getKernelBrowser()->getResponse()->headers->get('Location');
    Assert::assertSame($expected_url, $location_header);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^I do not follow redirects$/')]
  public function iDoNotFollowRedirects(): void
  {
    $this->getKernelBrowser()->followRedirects(false);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should be in json format$/')]
  public function theResponseShouldBeInJsonFormat(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    Assert::assertJson($response->getContent() ?: '');
  }

  #[\Behat\Step\Given('/^I have a request header "([^"]*)" with value "([^"]*)"$/')]
  #[\Behat\Step\Given('/^I have a request header "([^"]*)" with value \'([^\']*)\'$/')]
  public function iHaveARequestHeaderWithValue(string $name, string $value): void
  {
    $this->request_headers[$name] = $value;
  }

  #[\Behat\Step\Given('I have the following JSON request body:')]
  public function iHaveTheFollowingJsonRequestBody(PyStringNode $content): void
  {
    $this->request_content = $content->__toString();
  }

  /** For length limits, where the text itself would be unreadable in a feature file. */
  #[\Behat\Step\Given('I have a JSON request body with a :field of :length characters')]
  public function iHaveAJsonRequestBodyWithAFieldOfLength(string $field, int $length): void
  {
    $this->request_content = json_encode([$field => str_repeat('a', $length)], JSON_THROW_ON_ERROR);
  }

  /**
   * Dot path into the JSON response, e.g. "projects_count" or "data.0.projects_count".
   *
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the JSON response field :path should be :expected')]
  public function theJsonResponseFieldShouldBe(string $path, string $expected): void
  {
    $value = json_decode($this->getKernelBrowser()->getResponse()->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    foreach (explode('.', $path) as $key) {
      Assert::assertIsArray($value, sprintf('No JSON field "%s"', $path));
      Assert::assertArrayHasKey($key, $value, sprintf('No JSON field "%s"', $path));
      $value = $value[$key];
    }

    Assert::assertSame($expected, json_encode($value, JSON_THROW_ON_ERROR), sprintf('JSON field "%s"', $path));
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the JSON response should not have field :path')]
  public function theJsonResponseShouldNotHaveField(string $path): void
  {
    $value = json_decode($this->getKernelBrowser()->getResponse()->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $keys = explode('.', $path);
    foreach (array_slice($keys, 0, -1) as $key) {
      Assert::assertIsArray($value, sprintf('No JSON parent field "%s"', $path));
      Assert::assertArrayHasKey($key, $value, sprintf('No JSON parent field "%s"', $path));
      $value = $value[$key];
    }
    Assert::assertIsArray($value);
    Assert::assertArrayNotHasKey($keys[count($keys) - 1], $value, sprintf('Unexpected JSON field "%s"', $path));
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I should get the json object:$/')]
  public function iShouldGetTheJsonObject(PyStringNode $string): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $this->assertJsonRegex($string->getRaw(), $response->getContent() ?: '');
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('the response content must be empty')]
  public function theResponseContentMustBeEmpty(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    Assert::assertEmpty($response->getContent());
  }

  /**
   * @throws JWTEncodeFailureException
   */
  #[\Behat\Step\Given('I use a valid JWT Bearer token for :username')]
  public function iUseAValidJwtBearerTokenFor(string $username): void
  {
    /** @var JWTManager $jwt_manager */
    $jwt_manager = $this->getJwtManager();
    $user_manager = $this->getUserManager();
    $user = $user_manager->findUserByUsername($username);
    if ($user instanceof UserInterface) {
      $token = $jwt_manager->create($user);
    } else {
      $token = $this->getJwtEncoder()->encode(['username' => $username, 'exp' => 3600]);
    }

    $this->request_headers['HTTP_authorization'] = 'Bearer '.$token;
  }

  /**
   * @throws JWTEncodeFailureException
   */
  #[\Behat\Step\Given('I use a JWT Bearer token for :username issued :seconds seconds ago')]
  public function iUseAJwtBearerTokenForIssuedSecondsAgo(string $username, int $seconds): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertInstanceOf(UserInterface::class, $user);
    $token = $this->getJwtManager()->createFromPayload($user, ['iat' => time() - $seconds]);
    $this->request_headers['HTTP_authorization'] = 'Bearer '.$token;
  }

  #[\Behat\Step\Given('I use an empty JWT Bearer token')]
  public function iUseAnEmptyJwtBearerToken(): void
  {
    $this->request_headers['HTTP_authorization'] = '';
  }

  #[\Behat\Step\Given('I use an invalid JWT Bearer token')]
  public function iUseAnInvalidJwtBearerToken(): void
  {
    $this->request_headers['HTTP_authorization'] = 'Bearer invalid-token';
  }

  /**
   * @throws JWTEncodeFailureException
   */
  #[\Behat\Step\Given('I use an expired JWT Bearer token for :username')]
  public function iUseAnExpiredJwtBearerTokenFor(string $username): void
  {
    $token = $this->getJwtEncoder()->encode(['username' => $username, 'exp' => 1]);
    sleep(1);
    $this->request_headers['HTTP_authorization'] = 'Bearer '.$token;
  }

  #[\Behat\Step\When('I upload a project with :project_attribute')]
  public function iUploadAProjectWith(string $project_attribute): void
  {
    $filename = match ($project_attribute) {
      'a missing code.xml' => 'program_with_missing_code_xml.catrobat',
      'an invalid code.xml' => 'program_with_invalid_code_xml.catrobat',
      'a missing image' => 'program_with_missing_image.catrobat',
      'an additional image' => 'program_with_extra_image.catrobat',
      'an extra file' => 'program_with_too_many_files.catrobat',
      'valid parameters' => 'base.catrobat',
      'tags' => 'program_with_tags.catrobat',
      default => throw new PendingException('No case defined for "'.$project_attribute.'"'),
    };
    $this->uploadProject($this->FIXTURES_DIR.'GeneratedFixtures/'.$filename);
  }

  #[\Behat\Step\When('I upload an invalid project file')]
  public function iUploadAnInvalidProjectFile(): void
  {
    $this->uploadProject($this->FIXTURES_DIR.'/invalid_archive.catrobat');
  }

  /**
   * @param string $id The desired id of the uploaded project
   */
  #[\Behat\Step\When('I upload this generated project with id :id')]
  public function iUploadThisGeneratedProjectWithId(string $id): void
  {
    $this->uploadProject(sys_get_temp_dir().'/project_generated.catrobat', null, $id);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should not be a remix root')]
  public function theUploadedProjectShouldNotBeARemixRoot(): void
  {
    $this->theProjectShouldNotBeARemixRoot($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have remix migration date NOT NULL')]
  public function theUploadedProjectShouldHaveMigrationDateNotNull(): void
  {
    $project_manager = $this->getProjectManager();
    $uploaded_project = $project_manager->find($this->getIDOfLastUploadedProject());
    Assert::assertNotNull($uploaded_project->getRemixMigratedAt());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Given('the uploaded project should have a Scratch parent having id :id')]
  public function theUploadedProjectShouldHaveAScratchParentHavingScratchID(string $scratch_parent_id): void
  {
    $this->theProjectShouldHaveAScratchParentHavingScratchID($this->getIDOfLastUploadedProject(), $scratch_parent_id);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Given('the uploaded project should have no further Scratch parents')]
  public function theUploadedProjectShouldHaveNoFurtherScratchParents(): void
  {
    $this->theProjectShouldHaveNoFurtherScratchParents($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have a Catrobat forward ancestor having id :id and depth :depth')]
  public function theUploadedProjectShouldHaveACatrobatForwardAncestorHavingIdAndDepth(string $id, string $depth): void
  {
    $this->theProjectShouldHaveACatrobatForwardAncestorHavingIdAndDepth($this->getIDOfLastUploadedProject(), $id, $depth);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have a Catrobat forward ancestor having its own id and depth :depth')]
  public function theUploadedProjectShouldHaveACatrobatForwardAncestorHavingItsOwnIdAndDepth(string $depth): void
  {
    $this->theProjectShouldHaveACatrobatForwardAncestorHavingIdAndDepth($this->getIDOfLastUploadedProject(), $this->getIDOfLastUploadedProject(), $depth);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have a Catrobat backward parent having id :id')]
  public function theUploadedProjectShouldHaveACatrobatBackwardParentHavingId(string $id): void
  {
    $this->theProjectShouldHaveACatrobatBackwardParentHavingId($this->getIDOfLastUploadedProject(), $id);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have no Catrobat forward ancestors except self-relation')]
  public function theUploadedProjectShouldHaveNoCatrobatForwardAncestorsExceptSelfRelation(): void
  {
    $this->theProjectShouldHaveNoCatrobatForwardAncestorsExceptSelfRelation($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have no Catrobat backward parents')]
  public function theUploadedProjectShouldHaveNoCatrobatBackwardParents(): void
  {
    $this->theProjectShouldHaveNoCatrobatBackwardParents($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have no further Catrobat backward parents')]
  public function theUploadedProjectShouldHaveNoFurtherCatrobatBackwardParents(): void
  {
    $this->theProjectShouldHaveNoFurtherCatrobatBackwardParents($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have no Catrobat ancestors except self-relation')]
  public function theUploadedProjectShouldHaveNoCatrobatAncestors(): void
  {
    $this->theProjectShouldHaveNoCatrobatAncestors($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have no Scratch parents')]
  public function theUploadedProjectShouldHaveNoScratchParents(): void
  {
    $this->theProjectShouldHaveNoScratchParents($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have a Catrobat forward descendant having id :id and depth :depth')]
  public function theUploadedProjectShouldHaveCatrobatForwardDescendantHavingIdAndDepth(string $id, string $depth): void
  {
    $this->theProjectShouldHaveCatrobatForwardDescendantHavingIdAndDepth($this->getIDOfLastUploadedProject(), $id, $depth);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have no Catrobat forward descendants except self-relation')]
  public function theUploadedProjectShouldHaveNoCatrobatForwardDescendantsExceptSelfRelation(): void
  {
    $this->theProjectShouldHaveNoCatrobatForwardDescendantsExceptSelfRelation($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have no further Catrobat forward descendants')]
  public function theUploadedProjectShouldHaveNoFurtherCatrobatForwardDescendants(): void
  {
    $this->theProjectShouldHaveNoFurtherCatrobatForwardDescendants($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have RemixOf :value in the xml')]
  public function theUploadedProjectShouldHaveRemixOfInTheXml(string $value): void
  {
    $this->theProjectShouldHaveRemixofInTheXml($this->getIDOfLastUploadedProject(), $value);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('the uploaded project should have no further Catrobat forward ancestors')]
  public function theUploadedProjectShouldHaveNoFurtherCatrobatForwardAncestors(): void
  {
    $this->theProjectShouldHaveNoFurtherCatrobatForwardAncestors($this->getIDOfLastUploadedProject());
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\When('/^I report a build error$/')]
  public function iReportABuildError(): void
  {
    $id = 1;
    $url = '/app/ci/failed/'.$id.'?token=UPLOADTOKEN';
    $this->iGetFrom($url);
    Assert::assertEquals(200, $this->getKernelBrowser()
      ->getResponse()
      ->getStatusCode());
  }

  /**
   * @throws \JsonException
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^will get the following JSON:$/')]
  public function willGetTheFollowingJson(PyStringNode $string): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    Assert::assertEquals(200, $response->getStatusCode());

    $pattern = json_encode(json_decode($string->getRaw(), null, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR);
    $pattern = str_replace('\\', '\\\\', $pattern);
    Assert::assertMatchesRegularExpression($pattern, $response->getContent() ?: '');
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Given('/^I am a user with role "([^"]*)"$/')]
  public function iAmAUserWithRole(string $role): void
  {
    $this->insertUser([
      'role' => $role,
      'name' => 'generatedBehatUser',
    ]);

    $this->iPostLoginUserWithPassword('generatedBehatUser', '123456');
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the client response should contain "([^"]*)"$/')]
  public function theResponseShouldContain(string $needle): void
  {
    $content = $this->getResponseContent();
    Assert::assertStringContainsString($needle, $content, $needle.' not found in the response');
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('/^I save the next_cursor from the response$/')]
  public function iSaveTheNextCursorFromTheResponse(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $data = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    Assert::assertArrayHasKey('next_cursor', $data, 'Response does not contain next_cursor');
    Assert::assertNotNull($data['next_cursor'], 'next_cursor is null — no more pages');
    $this->saved_cursor = $data['next_cursor'];
  }

  /**
   * Follows the Content-Location of a 202 to the background job (GET /api/jobs/{id}), with the same headers.
   */
  #[\Behat\Step\When('/^I request the background job from the response$/')]
  public function iRequestTheBackgroundJobFromTheResponse(): void
  {
    $location = $this->getKernelBrowser()->getResponse()->headers->get('Content-Location');
    Assert::assertNotNull($location, 'The response has no Content-Location');
    $this->request_content = null;
    $this->iRequestWith('GET', $location);
  }

  #[\Behat\Step\When('/^I request page 2 with the saved cursor at "([^"]*)"$/')]
  public function iRequestPage2WithTheSavedCursorAt(string $url): void
  {
    Assert::assertNotNull($this->saved_cursor, 'No cursor saved — call "I save the next_cursor from the response" first');
    $separator = str_contains($url, '?') ? '&' : '?';
    $this->iRequestWith('GET', $url.$separator.'cursor='.urlencode($this->saved_cursor));
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain the URL of the uploaded project$/')]
  public function theResponseShouldContainALocationHeaderWithURLOfTheUploadedProject(): void
  {
    $uploaded_project = $this->getManager()->getRepository(Project::class)->findOneBy([
      'name' => 'test',
    ]);

    Assert::assertNotNull($uploaded_project);

    $location_header = $this->getKernelBrowser()->getResponse()->headers->get('Location');
    Assert::assertEquals('http://localhost/app/project/'.$uploaded_project->getId(), $location_header);

    $response = $this->getKernelBrowser()->getResponse();
    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertEquals('http://localhost/app/project/'.$uploaded_project->getId(), $responseArray['project_url']);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the client response should not contain "([^"]*)"$/')]
  public function theResponseShouldNotContain(string $needle): void
  {
    Assert::assertStringNotContainsString($needle, $this->getResponseContent());
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the client response should contain "([^"]*)" before "([^"]*)"$/')]
  public function theResponseShouldContainBefore(string $first, string $second): void
  {
    $content = $this->getResponseContent();
    $pos_first = strpos($content, $first);
    $pos_second = strpos($content, $second);
    Assert::assertNotFalse($pos_first, sprintf('"%s" not found in response', $first));
    Assert::assertNotFalse($pos_second, sprintf('"%s" not found in response', $second));
    Assert::assertLessThan($pos_second, $pos_first, sprintf('Expected "%s" before "%s" in response', $first, $second));
  }

  /**
   * @throws \Exception
   * @throws \Exception
   */
  #[\Behat\Step\When('/^I update this project$/')]
  public function iUpdateThisProject(): void
  {
    $pm = $this->getProjectManager();
    $project = $pm->find('1');
    if (!$project instanceof Project) {
      throw new \Exception('last project not found');
    }

    $file = $this->generateProjectFileWith([
      'name' => $project->getName(),
    ]);
    $this->uploadProject($file, $project->getUser());
  }

  #[\Behat\Step\Given('/^I am a logged in as super admin$/')]
  public function iAmALoggedInAsSuperAdmin(): void
  {
    $this->iAmAUserWithRole('ROLE_SUPER_ADMIN');
  }

  #[\Behat\Step\Given('/^I am logged in as normal user$/')]
  public function iAmLoggedInAsNormalUser(): void
  {
    $this->iAmAUserWithRole('ROLE_USER');
  }

  #[\Behat\Step\Given('/^I am a logged in as admin$/')]
  public function iAmALoggedInAsAdmin(): void
  {
    $this->iAmAUserWithRole('ROLE_ADMIN');
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^URI from "([^"]*)" should be "([^"]*)"$/')]
  public function uriFromShouldBe(string $arg1, string $arg2): void
  {
    $link = $this->getKernelBrowser()->getCrawler()->selectLink($arg1)->link();
    $absoluteUrl = $link->getUri();
    $parsedUrl = parse_url($absoluteUrl);
    $relativePath = \is_array($parsedUrl) ? ($parsedUrl['path'] ?? '') : '';
    Assert::assertEquals($arg2, $relativePath, 'expected: '.$arg2.'  get: '.$relativePath);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response Header should contain the key "([^"]*)"$/')]
  public function theResponseHeaderShouldContainTheKey(string $headerKey): void
  {
    $headers = $this->getKernelBrowser()->getResponse()->headers;
    Assert::assertTrue($headers->has($headerKey), 'Response header "'.$headerKey.'" not found');
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response Header should contain the key "([^"]*)" with the value \'([^\']*)\'$/')]
  public function theResponseHeaderShouldContainTheKeyWithTheValue(string $headerKey, string $headerValue): void
  {
    $headers = $this->getKernelBrowser()->getResponse()->headers;
    Assert::assertEquals($headerValue, $headers->get($headerKey),
      'expected: '.$headerKey.': '.$headerValue.
      "\nget: ".$headerKey.': '.$headers->get($headerKey));
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the project should get (.*)$/')]
  public function theProjectShouldGet(string $result): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $response_array = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $code = $response_array['statusCode'];
    match ($result) {
      'accepted' => Assert::assertEquals(200, $code, 'Project was rejected (Status code 200)'),
      'rejected' => Assert::assertNotEquals(200, $code, 'Project was NOT rejected'),
      default => new PendingException(),
    };
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^the response code should be "([^"]*)"$/')]
  public function theResponseCodeShouldBe(string $code): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    Assert::assertEquals($code, $response->getStatusCode(), 'Wrong response code. '.$response->getContent());
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain the following project:$/')]
  public function responseShouldContainTheFollowingProject(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $returned_project = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    $expected_project = $table->getHash();
    $stored_projects = $this->getStoredProjects($expected_project);
    $stored_project = $this->findProject($stored_projects, $returned_project['name']);

    $this->assertProjectsEqual($stored_project, $returned_project);
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain the following projects:$/')]
  #[\Behat\Step\Then('/^the response should contain projects in the following order:$/')]
  public function responseShouldContainProjectsInTheFollowingOrder(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $returned_projects = $responseArray['data'] ?? $responseArray;
    $expected_projects = $table->getHash();
    $stored_projects = $this->getStoredProjects($expected_projects);
    Assert::assertEquals(count($expected_projects), count($returned_projects), 'Number of returned projects should be '.count($expected_projects));

    foreach ($returned_projects as $returned_project) {
      $stored_project = $this->findProject($stored_projects, $returned_project['name']);
      $this->assertProjectsEqual($stored_project, $returned_project);
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain featured projects in the following order:$/')]
  public function responseShouldContainFeaturedProjectsInTheFollowingOrder(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $returned_projects = $responseArray['data'] ?? $responseArray;
    $expected_projects = $table->getHash();
    $stored_projects = $this->getStoredFeaturedProjects($expected_projects);
    Assert::assertEquals(count($expected_projects), count($returned_projects),
      'Number of returned projects should be '.count($expected_projects));

    foreach ($returned_projects as $returned_project) {
      $stored_project = $this->findProject($stored_projects, $returned_project['name']);
      foreach ($this->default_featured_project_structure as $key) {
        Assert::assertNotEmpty($stored_project);
        if ('featured_image' === $key) {
          // URLs embed a per-test timestamp; shape-check only.
          Assert::assertTrue(
            null === $returned_project['featured_image'] || is_array($returned_project['featured_image']),
            'featured_image must be null or an ImageVariants object'
          );
          continue;
        }
        Assert::assertEquals($returned_project[$key], $stored_project[$key]);
      }
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have the default projects model structure$/')]
  public function responseShouldHaveDefaultProjectsModelStructure(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $projects = $responseArray['data'] ?? $responseArray;

    /** @var array $project */
    foreach ($projects as $project) {
      Assert::assertCount(
        count($this->default_project_structure),
        $project,
        'Number of project fields should be '.count($this->default_project_structure));
      foreach ($this->default_project_structure as $key) {
        Assert::assertArrayHasKey($key, $project, 'Project should contain '.$key);
        Assert::assertTrue($this->checkProjectFieldsValue($project, $key), 'Project field '.$key.' has wrong value');
      }
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain the following users:$/')]
  #[\Behat\Step\Then('/^the response should contain users in the following order:$/')]
  public function responseShouldContainUsersInTheFollowingOrder(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $returned_users = $responseArray['data'] ?? $responseArray;
    $expected_users = $table->getHash();
    $stored_users = $this->getStoredUsers();

    Assert::assertEquals(count($returned_users), count($expected_users), 'Number of returned users should be '.count($expected_users));

    foreach ($returned_users as $returned_user) {
      $stored_user = $this->findUser($stored_users, $returned_user['username']);
      $this->assertUsersEqual($stored_user, $returned_user);
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('the response should contain the user :name')]
  public function responseShouldContainTheFollowingUser(string $name): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $returned_user = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $stored_users = $this->getStoredUsers();

    $stored_user = $this->findUser($stored_users, $name);
    $this->assertUsersEqual($stored_user, $returned_user);
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have the default users model structure$/')]
  public function responseShouldHaveDefaultUsersModelStructure(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    /** @var array<int,array<string,mixed>> $returned_users */
    $returned_users = $responseArray['data'] ?? $responseArray;

    foreach ($returned_users as $user) {
      Assert::assertEquals(count($this->default_user_structure), count($user),
        'Number of user fields should be '.count($this->default_user_structure));
      foreach ($this->default_user_structure as $key) {
        Assert::assertArrayHasKey($key, $user, 'User should contain '.$key);
        Assert::assertEquals($this->checkUserFieldsValue($user, $key), true);
      }
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have the user model structure(?: excluding "(?P<excluded>[^"]+)")?$/')]
  public function responseShouldHaveUserModelStructure(string $excluded = ''): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    /** @var array<string,mixed> $user */
    $user = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    $structure = array_diff($this->full_user_structure, '' === $excluded || '0' === $excluded ? [] : explode(',', $excluded));

    Assert::assertEquals(
      count($structure),
      count($user),
      'Number of user fields should be '.count($structure)
    );
    foreach ($structure as $key) {
      Assert::assertArrayHasKey($key, $user, 'User should contain '.$key);
      Assert::assertEquals($this->checkUserFieldsValue($user, $key), true);
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have the survey model structure$/')]
  public function responseShouldHaveSurveyModelStructure(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    /** @var array<string,mixed> $survey */
    $survey = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertEquals(count($this->survey_structure), count($survey),
      'Number of survey fields should be '.count($this->survey_structure));
    foreach ($this->survey_structure as $key) {
      Assert::assertArrayHasKey($key, $survey, 'Survey should contain '.$key);
      Assert::assertEquals($this->checkSurveyFieldsValue($survey, $key), true);
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have the project model structure$/')]
  public function responseShouldHaveProjectModelStructure(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    /** @var array<string,mixed> $project */
    $project = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertEquals(count($project), count($this->full_project_structure),
      'Number of project fields should be '.count($this->full_project_structure));
    foreach ($this->full_project_structure as $key) {
      Assert::assertArrayHasKey($key, $project, 'Project should contain '.$key);
      Assert::assertEquals($this->checkProjectFieldsValue($project, $key), true);
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have the default featured projects model structure$/')]
  public function responseShouldHaveDefaultFeaturedProjectsModelStructure(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    /** @var array<int,array<string,mixed>> $returned_projects */
    $returned_projects = $responseArray['data'] ?? $responseArray;

    foreach ($returned_projects as $project) {
      Assert::assertEquals(count($this->default_featured_project_structure), count($project),
        'Number of project fields should be '.count($this->default_featured_project_structure));
      foreach ($this->default_featured_project_structure as $key) {
        Assert::assertArrayHasKey($key, $project, 'Project should contain '.$key);
        Assert::assertEquals($this->checkFeaturedProjectFieldsValue($project, $key), true);
      }
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have the default media files model structure$/')]
  public function responseShouldHaveDefaultMediaFilesModelStructure(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    /** @var array<int,array<string,mixed>> $returned_media_files */
    $returned_media_files = $responseArray['data'] ?? $responseArray;

    foreach ($returned_media_files as $project) {
      Assert::assertEquals(count($project), count($this->default_media_file_structure),
        'Number of project fields should be '.count($this->default_media_file_structure));
      foreach ($this->default_media_file_structure as $key) {
        Assert::assertArrayHasKey($key, $project, 'Project should contain '.$key);
        Assert::assertEquals($this->checkMediaFileFieldsValue($project, $key), true);
      }
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have language list structure$/')]
  public function responseShouldHaveLanguageListStructure(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $returned_languages = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    $all_locales = array_filter(Locales::getNames(), static fn ($key): bool => 2 === strlen((string) $key) || 5 === strlen((string) $key), ARRAY_FILTER_USE_KEY);
    $all_locales_count = count($all_locales);

    Assert::assertEquals($all_locales_count, count($returned_languages),
      'Number of languages should be '.$all_locales_count);

    foreach ($returned_languages as $language_code => $display_text) {
      Assert::assertEquals('string', gettype($language_code));
      Assert::assertTrue(2 === strlen((string) $language_code) || 5 === strlen((string) $language_code));
      Assert::assertEquals('string', gettype($display_text));
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain the following languages:$/')]
  public function responseShouldContainTheFollowingLanguages(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $returned_languages = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    foreach ($table as $row) {
      Assert::assertArrayHasKey($row['Language Code'], $returned_languages);
      Assert::assertEquals($row['Display Name'], $returned_languages[$row['Language Code']]);
    }
  }

  #[\Behat\Step\Then('/^I set request language to "([^"]*)"$/')]
  public function iSetRequestLanguageTo(string $language): void
  {
    match ($language) {
      'English' => $this->iSetCookie('hl', 'en'),
      'Deutsch' => $this->iSetCookie('hl', 'de_DE'),
      'French' => $this->iSetCookie('hl', 'fr_FR'),
      default => throw new \InvalidArgumentException('Invalid language: '.$language),
    };
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I set cookie "([^"]*)" to "([^"]*)"$/')]
  public function iSetCookie(string $key, string $value): void
  {
    $this->getKernelBrowser()->getCookieJar()->set(new Cookie($key, $value));
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain media files in the following order:$/')]
  public function responseShouldContainMediaFilesInTheFollowingOrder(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $returned_files = $responseArray['data'] ?? $responseArray;
    $expected_files = $table->getHash();
    $stored_files = $this->getStoredMediaFiles($expected_files);

    Assert::assertEquals(count($returned_files), count($expected_files),
      'Number of returned projects should be '.count($expected_files));
    foreach ($returned_files as $returned_file) {
      $stored_file = $this->findProject($stored_files, $returned_file['name']);
      foreach ($this->default_media_file_structure as $key) {
        Assert::assertNotEmpty($stored_file);
        Assert::assertEquals($returned_file[$key], $stored_file[$key]);
      }
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain (\d+) projects$/')]
  public function responseShouldContainNumberProjects(int $projects): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $returned_projects = $responseArray['data'] ?? $responseArray;

    Assert::assertEquals(count($returned_projects), $projects,
      'Number of returned projects should be '.count($returned_projects));
  }

  #[\Behat\Step\Then('the search response should contain :count projects')]
  public function theSearchResponseShouldContainProjects(int $count): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $data = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertArrayHasKey('projects', $data);
    Assert::assertCount($count, $data['projects'], "Expected {$count} projects in response.");
  }

  #[\Behat\Step\Then('the search response should contain :count users')]
  public function theSearchResponseShouldContainUsers(int $count): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $data = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertArrayHasKey('users', $data);
    Assert::assertCount($count, $data['users'], "Expected {$count} users in response.");
  }

  #[\Behat\Step\Then('the search response should contain the following projects:')]
  public function theSearchResponseShouldContainTheFollowingProjects(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $data = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $expectedProjects = $table->getHash();

    Assert::assertArrayHasKey('projects', $data);
    $returnedProjects = $data['projects'];

    foreach ($expectedProjects as $expected) {
      $found = false;
      foreach ($returnedProjects as $project) {
        if ($project['name'] === $expected['Name']) {
          $found = true;
          break;
        }
      }
      Assert::assertTrue($found, 'Project "'.$expected['Name'].'" not found in search response.');
    }
  }

  #[\Behat\Step\Then('the search response should not contain any :key')]
  public function theSearchResponseShouldNotContainAny(string $key): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $data = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertTrue(
      !isset($data[$key]),
      'Expected no '.$key.' in response.'
    );
  }

  #[\Behat\Step\Then('the search response should contain the following users:')]
  public function theSearchResponseShouldContainTheFollowingUsers(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $data = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $expectedUsers = $table->getHash();

    Assert::assertArrayHasKey('users', $data);
    $returnedUsers = $data['users'];

    foreach ($expectedUsers as $expected) {
      $found = false;
      foreach ($returnedUsers as $user) {
        if ($user['username'] === $expected['Name']) {
          $found = true;
          break;
        }
      }
      Assert::assertTrue($found, 'User "'.$expected['Name'].'" not found in search response.');
    }
  }

  #[\Behat\Step\Then('the search response should contain :count studios')]
  public function theSearchResponseShouldContainStudios(int $count): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $data = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertArrayHasKey('studios', $data);
    Assert::assertCount($count, $data['studios'], "Expected {$count} studios in response.");
  }

  #[\Behat\Step\Then('the search response should contain :count scratch_projects')]
  public function theSearchResponseShouldContainScratchProjects(int $count): void
  {
    $data = json_decode($this->getKernelBrowser()->getResponse()->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertIsArray($data['scratch_projects'] ?? null);
    Assert::assertCount($count, $data['scratch_projects'], "Expected {$count} Scratch projects in response.");
    // The total counts Scratch's page before already imported projects are left out, so it can be larger.
    Assert::assertGreaterThanOrEqual($count, $data['scratch_projects_total'] ?? null);
  }

  #[\Behat\Step\Then('the search response should contain the following studios:')]
  public function theSearchResponseShouldContainTheFollowingStudios(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $data = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $expectedStudios = $table->getHash();

    Assert::assertArrayHasKey('studios', $data);
    $returnedStudios = $data['studios'];

    foreach ($expectedStudios as $expected) {
      $found = false;
      foreach ($returnedStudios as $studio) {
        if ($studio['name'] === $expected['Name']) {
          $found = true;
          break;
        }
      }
      Assert::assertTrue($found, 'Studio "'.$expected['Name'].'" not found in search response.');
    }
  }

  #[\Behat\Step\Given('/^I have a parameter "([^"]*)" with an invalid md5checksum of my file$/')]
  public function iHaveAParameterWithAnInvalidMdchecksumOfMyFile(string $parameter): void
  {
    $this->request_parameters[$parameter] = 'INVALIDCHECKSUM';
  }

  /**
   * @param string $parameter The HTTP request parameter holding the checksum
   */
  #[\Behat\Step\Given('/^I have a parameter ":parameter" with the md5checksum of the file to be uploaded$/')]
  public function iHaveAParameterWithTheMdChecksumOfTheUploadFile(string $parameter): void
  {
    $this->request_parameters[$parameter] = md5_file($this->request_files['file']->getPathname());
  }

  #[\Behat\Step\Given('/^I have the POST parameters:$/')]
  public function iHaveThePostParameters(TableNode $table): void
  {
    foreach ($table->getHash() as $parameter) {
      $this->request_parameters[$parameter['name']] = $parameter['value'];
    }
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^i should receive a project file$/')]
  public function iShouldReceiveAProjectFile(): void
  {
    $content_type = $this->getKernelBrowser()->getResponse()->headers->get('Content-Type');
    Assert::assertEquals('application/zip', $content_type);
  }

  /**
   * @throws \JsonException
   */
  #[\Behat\Step\Then('it should be updated')]
  public function itShouldBeUpdated(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $location = $responseArray['project_url'];

    Assert::assertNotNull($location);
  }

  #[\Behat\Step\Given('I try to upload a project with unnecessary files')]
  public function iTryToUploadAProjectWithUnnecessaryFiles(): void
  {
    $this->uploadProject($this->FIXTURES_DIR.'unnecessaryFiles.catrobat');
  }

  #[\Behat\Step\Given('I try to upload a project with scenes and unnecessary files')]
  public function iTryToUploadAProjectWithScenesAndUnnecessaryFiles(): void
  {
    $this->uploadProject($this->FIXTURES_DIR.'unnecessaryFilesInScenes.catrobat');
  }

  #[\Behat\Step\When('I upload this generated project')]
  #[\Behat\Step\When('I upload a generated project')]
  public function iUploadThisGeneratedProject(): void
  {
    $this->uploadProject(sys_get_temp_dir().'/project_generated.catrobat');
  }

  /**
   * @param string $username The name of the user uploading the project
   */
  #[\Behat\Step\When('user :username uploads this generated project')]
  public function userUploadThisGeneratedProject(string $username): void
  {
    $this::userUploadThisGeneratedProjectWithID($username, '');
  }

  /**
   * @param string $username The name of the user uploading the project
   * @param string $id       Desired id of the project
   */
  #[\Behat\Step\When('user :username uploads this generated project, ID :id')]
  public function userUploadThisGeneratedProjectWithID(string $username, string $id): void
  {
    /** @var User|null $user */
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertNotNull($user);
    $this->uploadProject(sys_get_temp_dir().'/project_generated.catrobat', $user, $id);
  }

  #[\Behat\Step\When('I upload the project with the id ":id"')]
  public function iUploadAProjectWithId(string $id): void
  {
    $this->uploadProject(sys_get_temp_dir().'/project_generated.catrobat', null, $id);
  }

  #[\Behat\Step\When('I upload the generated project with the id :id and name :name')]
  public function iUploadTheGeneratedProjectWithIdAndName(string $id, string $name): void
  {
    $this->uploadProject(sys_get_temp_dir().'/project_generated.catrobat', null, $id);

    /** @var Project $project */
    $project = $this->getProjectManager()->find($id);
    $project->setName($name);
    $this->getProjectManager()->save($project);

    $this->new_uploaded_projects[] = $project;
  }

  #[\Behat\Step\When('I upload this generated project again without extensions')]
  public function iUploadTheGeneratedProjectAgainWithoutExtensions(): void
  {
    $this->iHaveAProjectWithAs('name', 'extensions');
    $this->iUploadThisGeneratedProject();
  }

  #[\Behat\Step\When('I upload another project with name set to :name and url set to :url')]
  public function iUploadAnotherProjectWithNameSetToAndUrlSetTo(string $name, string $url): void
  {
    $this->iHaveAProjectWithAsTwoHeaderFields('name', $name, 'url', $url);
    $this->iUploadThisGeneratedProject();
  }

  #[\Behat\Step\When('I upload another project with name set to :arg1, url set to :arg2 and catrobatLanguageVersion set to :arg3')]
  public function iUploadAnotherProjectWithNameSetToUrlSetToAndCatrobatLanguageVersionSetTo(string $name, string $url, string $catrobat_language_version): void
  {
    $this->iHaveAProjectWithAsMultipleHeaderFields('name', $name, 'url', $url,
      'catrobatLanguageVersion', $catrobat_language_version);
    $this->iUploadThisGeneratedProject();
  }

  /**
   * @param string $tags The tags of the project
   *
   * @throws \Exception
   */
  #[\Behat\Step\When('I upload this generated project again with the tags :arg1')]
  public function iUploadThisProjectAgainWithTheTags(string $tags): void
  {
    $this->generateProjectFileWith([
      'tags' => $tags,
    ]);
    $file = sys_get_temp_dir().'/project_generated.catrobat';
    $this->uploadProject($file);
  }

  #[\Behat\Step\Given('/^I have a parameter "([^"]*)" with value "([^"]*)"$/')]
  public function iHaveAParameterWithValue(string $name, string $value): void
  {
    $this->request_parameters[$name] = $value;
  }

  /**
   * @param string $language The desired language
   */
  #[\Behat\Step\Given('I use the :language app')]
  public function iUseTheApp(string $language): void
  {
    $deviceLanguage = match ($language) {
      'english' => 'en',
      'german' => 'de',
      default => 'NotExisting',
    };

    $this->iHaveARequestHeaderWithValue('HTTP_ACCEPT_LANGUAGE', $deviceLanguage);
  }

  #[\Behat\Step\Given('/^the server name is "([^"]*)"$/')]
  public function theServerNameIs(string $name): void
  {
    $this->request_headers['HTTP_HOST'] = $name;
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^I have a project with "([^"]*)" set to "([^"]*)" and "([^"]*)" set to "([^"]*)"$/')]
  public function iHaveAProjectWithAsTwoHeaderFields(string $key1, string $value1, string $key2, string $value2): void
  {
    $this->generateProjectFileWith([
      $key1 => $value1,
      $key2 => $value2,
    ]);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('I have a project with :key1 set to :value1, :key2 set to :value2 and :key3 set to :value3')]
  public function iHaveAProjectWithAsMultipleHeaderFields(string $key1, string $value1, string $key2, string $value2, string $key3, string $value3): void
  {
    $this->generateProjectFileWith([
      $key1 => $value1,
      $key2 => $value2,
      $key3 => $value3,
    ]);
  }

  #[\Behat\Step\Given('I have a valid Catrobat file')]
  public function iHaveAValidCatrobatFile(): void
  {
    $filepath = $this->FIXTURES_DIR.'test.catrobat';
    Assert::assertTrue(file_exists($filepath), 'File not found');
    $this->request_files = [];
    $this->request_files['file'] = new UploadedFile($filepath, 'test.catrobat');
  }

  #[\Behat\Step\Given('I add the file :fileName from path :fixturePath as :key')]
  #[\Behat\Step\Given('I add the file :fileName from path :fixturePath as :key with the client name :clientName')]
  public function iSendAValidFileWithKey(string $fileName, string $fixturePath, string $key, ?string $clientName = null): void
  {
    $filepath = $this->FIXTURES_DIR.$fixturePath.'/'.$fileName;
    Assert::assertTrue(file_exists($filepath), 'File not found: '.$filepath);
    $tempFilePath = sys_get_temp_dir().'/'.uniqid('upload_', true).'_'.$fileName;
    copy($filepath, $tempFilePath);
    $this->request_files[$key] = new UploadedFile($tempFilePath, $clientName ?? $fileName);
  }

  #[\Behat\Step\Given('I have a broken Catrobat file')]
  public function iHaveABrokenCatrobatFile(): void
  {
    $filepath = $this->FIXTURES_DIR.'broken.catrobat';
    Assert::assertTrue(file_exists($filepath), 'File not found');
    $this->request_files = [];
    $this->request_files['file'] = new UploadedFile($filepath, 'broken.catrobat');
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^I have a project with "([^"]*)" set to "([^"]*)"$/')]
  #[\Behat\Step\Given('/^there is a project with "([^"]*)" set to "([^"]*)"$/')]
  public function iHaveAProjectWithAs(string $key, string $value): void
  {
    $this->generateProjectFileWith([
      $key => $value,
    ]);
  }

  // to df ->
  #[\Behat\Step\Then('/^the project "([^"]*)" should be a remix root$/')]
  public function theProjectShouldBeARemixRoot(string $project_id): void
  {
    $project_manager = $this->getProjectManager();
    $uploaded_project = $project_manager->find($project_id);
    Assert::assertTrue($uploaded_project->isRemixRoot());
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should not be a remix root$/')]
  public function theProjectShouldNotBeARemixRoot(string $project_id): void
  {
    $project_manager = $this->getProjectManager();
    /** @var Project $uploaded_project */
    $uploaded_project = $project_manager->find($project_id);
    Assert::assertFalse($uploaded_project->isRemixRoot());
  }

  #[\Behat\Step\Given('/^the project "([^"]*)" should have a Scratch parent having id "([^"]*)"$/')]
  public function theProjectShouldHaveAScratchParentHavingScratchID(string $project_id, string $scratch_parent_id): void
  {
    $direct_edge_relation = $this->getScratchProjectRemixRepository()->findOneBy([
      'scratch_parent_id' => $scratch_parent_id,
      'catrobat_child_id' => $project_id,
    ]);

    Assert::assertNotNull($direct_edge_relation);
    $this->checked_catrobat_remix_forward_ancestor_relations[$direct_edge_relation->getUniqueKey()] =
      $direct_edge_relation;
  }

  #[\Behat\Step\Given('/^the project "([^"]*)" should have no further Scratch parents$/')]
  public function theProjectShouldHaveNoFurtherScratchParents(string $project_id): void
  {
    $direct_edge_relations = $this->getScratchProjectRemixRepository()->findBy([
      'catrobat_child_id' => $project_id,
    ]);

    $further_scratch_parent_relations = array_filter($direct_edge_relations,
      fn (ScratchProjectRemixRelation $relation): bool => !array_key_exists(
        $relation->getUniqueKey(), $this->checked_catrobat_remix_forward_ancestor_relations
      ));

    Assert::assertCount(0, $further_scratch_parent_relations);
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have a Catrobat forward ancestor having id "([^"]*)" and depth "([^"]*)"$/')]
  public function theProjectShouldHaveACatrobatForwardAncestorHavingIdAndDepth(string $project_id, string $ancestor_project_id, string $depth): void
  {
    $forward_ancestor_relation = $this->getProjectRemixForwardRepository()->findOneBy([
      'ancestor_id' => $ancestor_project_id,
      'descendant_id' => $project_id,
      'depth' => $depth,
    ]);

    Assert::assertNotNull($forward_ancestor_relation);
    $this->checked_catrobat_remix_forward_ancestor_relations[$forward_ancestor_relation->getUniqueKey()] =
      $forward_ancestor_relation;
    if ($project_id !== $ancestor_project_id) {
      return;
    }
    if (0 != $depth) {
      return;
    }
    $this->checked_catrobat_remix_forward_descendant_relations[$forward_ancestor_relation->getUniqueKey()] =
      $forward_ancestor_relation;
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have a Catrobat backward parent having id "([^"]*)"$/')]
  public function theProjectShouldHaveACatrobatBackwardParentHavingId(string $project_id, string $backward_parent_project_id): void
  {
    $backward_parent_relation = $this->getProjectRemixBackwardRepository()->findOneBy([
      'parent_id' => $backward_parent_project_id,
      'child_id' => $project_id,
    ]);

    Assert::assertNotNull($backward_parent_relation);
    $this->checked_catrobat_remix_backward_relations[$backward_parent_relation->getUniqueKey()] =
      $backward_parent_relation;
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have no Catrobat forward ancestors except self-relation$/')]
  public function theProjectShouldHaveNoCatrobatForwardAncestorsExceptSelfRelation(string $project_id): void
  {
    $forward_ancestors_including_self_referencing_relation = $this
      ->getProjectRemixForwardRepository()
      ->findBy(['descendant_id' => $project_id])
    ;

    Assert::assertCount(0, array_filter($forward_ancestors_including_self_referencing_relation,
      static fn (ProjectRemixRelation $relation): bool => $relation->getDepth() >= 1));
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have no further Catrobat forward ancestors$/')]
  public function theProjectShouldHaveNoFurtherCatrobatForwardAncestors(string $project_id): void
  {
    $forward_ancestors_including_self_referencing_relation = $this
      ->getProjectRemixForwardRepository()
      ->findBy(['descendant_id' => $project_id])
    ;

    $further_forward_ancestor_relations = array_filter($forward_ancestors_including_self_referencing_relation,
      fn (ProjectRemixRelation $relation): bool => !array_key_exists(
        $relation->getUniqueKey(), $this->checked_catrobat_remix_forward_ancestor_relations
      ));

    Assert::assertCount(0, $further_forward_ancestor_relations);
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have no Catrobat backward parents$/')]
  public function theProjectShouldHaveNoCatrobatBackwardParents(string $project_id): void
  {
    $backward_parent_relations = $this->getProjectRemixBackwardRepository()->findBy(['child_id' => $project_id]);
    Assert::assertCount(0, $backward_parent_relations);
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have no further Catrobat backward parents$/')]
  public function theProjectShouldHaveNoFurtherCatrobatBackwardParents(string $project_id): void
  {
    $backward_parent_relations = $this->getProjectRemixBackwardRepository()->findBy(['child_id' => $project_id]);

    $further_backward_parent_relations = array_filter($backward_parent_relations,
      fn (ProjectRemixBackwardRelation $relation): bool => !array_key_exists(
        $relation->getUniqueKey(), $this->checked_catrobat_remix_backward_relations
      ));

    Assert::assertCount(0, $further_backward_parent_relations);
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have no Catrobat ancestors except self-relation$/')]
  public function theProjectShouldHaveNoCatrobatAncestors(string $project_id): void
  {
    $this->theProjectShouldHaveNoCatrobatForwardAncestorsExceptSelfRelation($project_id);
    $this->theProjectShouldHaveNoCatrobatBackwardParents($project_id);
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have no Scratch parents$/')]
  public function theProjectShouldHaveNoScratchParents(string $project_id): void
  {
    $scratch_parents = $this->getScratchProjectRemixRepository()->findBy(['catrobat_child_id' => $project_id]);
    Assert::assertCount(0, $scratch_parents);
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have a Catrobat forward descendant having id "([^"]*)" and depth "([^"]*)"$/')]
  public function theProjectShouldHaveCatrobatForwardDescendantHavingIdAndDepth(string $project_id, string $descendant_project_id, string $depth): void
  {
    /** @var ProjectRemixRelation|null $forward_descendant_relation */
    $forward_descendant_relation = $this->getProjectRemixForwardRepository()->findOneBy([
      'ancestor_id' => $project_id,
      'descendant_id' => $descendant_project_id,
      'depth' => $depth,
    ]);

    Assert::assertNotNull($forward_descendant_relation);
    $this->checked_catrobat_remix_forward_descendant_relations[$forward_descendant_relation->getUniqueKey()] =
      $forward_descendant_relation;
    if ($project_id !== $descendant_project_id) {
      return;
    }
    if (0 != $depth) {
      return;
    }
    $this->checked_catrobat_remix_forward_ancestor_relations[$forward_descendant_relation->getUniqueKey()] =
      $forward_descendant_relation;
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have no Catrobat forward descendants except self-relation$/')]
  public function theProjectShouldHaveNoCatrobatForwardDescendantsExceptSelfRelation(string $project_id): void
  {
    $forward_ancestors_including_self_referencing_relation = $this
      ->getProjectRemixForwardRepository()
      ->findBy(['ancestor_id' => $project_id])
    ;

    Assert::assertCount(0, array_filter($forward_ancestors_including_self_referencing_relation,
      static fn (ProjectRemixRelation $relation): bool => $relation->getDepth() >= 1));
  }

  #[\Behat\Step\Then('the project :project_id should have no further Catrobat forward descendants')]
  public function theProjectShouldHaveNoFurtherCatrobatForwardDescendants(string $project_id): void
  {
    $forward_descendants_including_self_referencing_relation = $this
      ->getProjectRemixForwardRepository()
      ->findBy(['ancestor_id' => $project_id])
    ;

    $further_forward_descendant_relations = array_filter($forward_descendants_including_self_referencing_relation,
      fn (ProjectRemixRelation $relation): bool => !array_key_exists(
        $relation->getUniqueKey(), $this->checked_catrobat_remix_forward_descendant_relations
      ));

    Assert::assertCount(0, $further_forward_descendant_relations);
  }

  #[\Behat\Step\Then('/^the project "([^"]*)" should have RemixOf "([^"]*)" in the xml$/')]
  public function theProjectShouldHaveRemixofInTheXml(string $project_id, string $value): void
  {
    $project_manager = $this->getProjectManager();
    /** @var Project $uploaded_project */
    $uploaded_project = $project_manager->find($project_id);
    $efr = $this->getExtractedFileRepository();
    $extracted_catrobat_file = $efr->loadProjectExtractedFile($uploaded_project);
    $project_xml_prop = $extracted_catrobat_file->getProjectXmlProperties();
    Assert::assertEquals($value, $project_xml_prop->header->remixOf->__toString());
  }

  #[\Behat\Step\Given('/^I use a (debug|release) catroid build useragent$/')]
  public function iHaveSpecificBuild(string $build_type): void
  {
    $this->iUseTheUserAgentParameterized('0.998', Flavor::POCKETCODE, '0.9.60', $build_type);
  }

  // --------------------------------------------------------------------------------------------------------------------
  //  Error Logging
  // --------------------------------------------------------------------------------------------------------------------
  #[\Behat\Hook\AfterStep]
  public function saveResponseToFile(AfterStepScope $scope): void
  {
    if ('' === $this->ERROR_DIR) {
      return;
    }

    try {
      if (!$scope->getTestResult()->isPassed()) {
        $response = $this->getKernelBrowser()->getResponse();
        if ('' != $response->getContent()) {
          file_put_contents($this->ERROR_DIR.'errors.json', $response->getContent());
        }
      }
    } catch (\Exception) {
      file_put_contents($this->ERROR_DIR.'errors.json', '');
    }
  }

  #[\Behat\Step\Then('the Scratch project :scratch_id should be converted to :name version :version by :scratch_username')]
  public function theScratchProjectShouldBeConvertedTo(int $scratch_id, string $name, int $version, string $scratch_username): void
  {
    $project = $this->findProjectConvertedFromScratch($scratch_id);
    Assert::assertSame($name, $project->getName());
    Assert::assertSame($version, $project->getVersion());
    Assert::assertGreaterThan(0, $project->getFilesize());
    $author = $project->getUser();
    Assert::assertNotNull($author);
    Assert::assertNotNull($author->getScratchUserId(), 'The author is not a Scratch shadow user');
    Assert::assertSame($scratch_username, $author->getScratchUsername());
  }

  #[\Behat\Step\Given('the project converted from Scratch project :scratch_id was made by converter version :version')]
  public function theProjectConvertedFromScratchProjectWasMadeByConverterVersion(int $scratch_id, int $version): void
  {
    $project = $this->findProjectConvertedFromScratch($scratch_id);
    $project->setScratchConverterVersion($version);
    $this->getManager()->flush();
  }

  #[\Behat\Step\When('I download the project converted from Scratch project :scratch_id')]
  public function iDownloadTheProjectConvertedFromScratchProject(int $scratch_id): void
  {
    $this->iRequestWith('GET', '/api/projects/'.$this->findProjectConvertedFromScratch($scratch_id)->getId().'/catrobat');
  }

  private function findProjectConvertedFromScratch(int $scratch_id): Project
  {
    // The request ran in another kernel; don't trust this entity manager's copies.
    $this->getManager()->clear();
    $project = $this->getProjectManager()->findOneByScratchId($scratch_id);
    Assert::assertNotNull($project, 'No project was converted from Scratch project '.$scratch_id);

    return $project;
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I should be redirected to a catrobat project$/')]
  public function iShouldBeRedirectedToACatrobatProject(): void
  {
    Assert::assertStringStartsWith('/app/project/', $this->getKernelBrowser()->getRequest()->getPathInfo());
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain all categories$/')]
  public function theResponseShouldContainAllCategories(): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $expected_categories = ['popular', 'random', 'trending'];
    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $categories = $responseArray['data'] ?? $responseArray;
    Assert::assertEquals(count($expected_categories), count($categories), 'Number of returned projects should be '.count($expected_categories));

    foreach ($categories as $category) {
      Assert::assertIsString($category['type']);
      Assert::assertIsString($category['name']);
      Assert::assertIsArray($category['projects_list']);
      foreach ($category['projects_list'] as $project) {
        Assert::assertIsArray($project);
        Assert::assertEquals(count($this->default_project_structure), count($project),
          'Number of project fields should be '.count($this->default_project_structure));
        foreach ($this->default_project_structure as $key) {
          Assert::assertArrayHasKey($key, $project, 'Project should contain '.$key);
          Assert::assertEquals($this->checkProjectFieldsValue($project, $key), true);
        }
      }
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should contain example projects in the following order:$/')]
  public function theResponseShouldContainExampleProjectsInTheFollowingOrder(TableNode $table): void
  {
    $response = $this->getKernelBrowser()->getResponse();

    $responseArray = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);
    $returned_projects = $responseArray['data'] ?? $responseArray;
    $expected_projects = $table->getHash();
    $stored_projects = $this->getStoredProjects($expected_projects);
    Assert::assertEquals(count($expected_projects), count($returned_projects), 'Number of returned projects should be '.count($expected_projects));

    foreach ($returned_projects as $returned_project) {
      $stored_project = $this->findProject($stored_projects, $returned_project['name']);
      Assert::assertNotEmpty($stored_project);
      $this->testExampleProjectStructure($stored_project, $returned_project);
    }
  }

  /**
   * @throws \JsonException
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^the response should have the default extended user model structure$/')]
  public function theResponseShouldHaveTheExtendedUserModelStructure(): void
  {
    $response = $this->getKernelBrowser()->getResponse();
    /** @var array<string,mixed> $user */
    $user = json_decode($response->getContent() ?: '', true, 512, JSON_THROW_ON_ERROR);

    Assert::assertEquals(count($this->default_user_structure_extended), count($user),
      'Number of user fields should be '.count($this->default_user_structure_extended));
    foreach ($this->default_user_structure_extended as $key) {
      Assert::assertArrayHasKey($key, $user, 'User should contain '.$key);
      Assert::assertEquals($this->checkUserFieldsValue($user, $key), true);
    }
  }

  /**
   * @throws \JsonException
   */
  private function getAuthenticationRequestBody(string $username, string $password): string
  {
    $credentials = [
      'username' => $username,
      'password' => $password,
    ];

    return json_encode($credentials, JSON_THROW_ON_ERROR);
  }

  private function findProject(array $projects, string $wanted_project_name): array
  {
    foreach ($projects as $project) {
      if ($project['name'] === $wanted_project_name) {
        return $project;
      }
    }

    return [];
  }

  private function findUser(array $users, string $wanted_user_name): array
  {
    foreach ($users as $user) {
      if ($user['username'] === $wanted_user_name) {
        return $user;
      }
    }

    return [];
  }

  private function expectProject(array $projects, string $value): bool
  {
    return array_any($projects, fn ($project): bool => $project['Name'] === $value);
  }

  private function getStoredProjects(array $expected_projects): array
  {
    $projects = array_merge($this->dataFixturesContext->getProjects(), $this->new_uploaded_projects);
    $stored_projects = [];
    /** @var Project $project */
    foreach ($projects as $project) {
      if (!$this->expectProject($expected_projects, $project->getName())) {
        continue;
      }

      $result = [
        'id' => $project->getId(),
        'name' => $project->getName(),
        'author' => $project->getUser()->getUserIdentifier(),
        'description' => $project->getDescription(),
        'version' => $project->getCatrobatVersionName(),
        'views' => $project->getViews(),
        'download' => $project->getDownloads(),
        'private' => $project->getPrivate(),
        'flavor' => $project->getFlavor(),
        'project_url' => 'http://localhost/app/project/'.$project->getId(),
        'download_url' => 'http://localhost/api/projects/'.$project->getId().'/catrobat',
        'filesize' => ($project->getFilesize() / 1_048_576),
      ];
      $stored_projects[] = $result;
    }

    return $stored_projects;
  }

  private function getStoredFeaturedProjects(array $expected_projects): array
  {
    $featured_projects = $this->dataFixturesContext->getFeaturedProjects();
    $projects = [];
    /** @var FeaturedProject $featured_project */
    foreach ($featured_projects as $featured_project) {
      if (!$this->expectProject($expected_projects, $featured_project->getProject()->getName())) {
        continue;
      }

      $url = $featured_project->getUrl();
      $project_url = 'http://localhost/app/project/'.$featured_project->getProject()->getId();
      if (empty($url)) {
        $url = $project_url;
      } else {
        $project_url = null;
      }

      $result = [
        'id' => $featured_project->getId(),
        'name' => $featured_project->getProject()->getName(),
        'author' => $featured_project->getProject()->getUser()->getUserIdentifier(),
        'project_id' => $featured_project->getProject()->getId(),
        'project_url' => $project_url,
        'url' => $url,
        'featured_image' => null,
      ];
      $projects[] = $result;
    }

    return $projects;
  }

  private function getStoredMediaFiles(array $expected_projects): array
  {
    $media_projects = $this->dataFixturesContext->getMediaFiles();
    $projects = [];
    foreach ($media_projects as $project) {
      if (!$this->expectProject($expected_projects, $project['name'])) {
        continue;
      }

      $projects[] = $project;
    }

    return $projects;
  }

  private function getStoredUsers(): array
  {
    $stored_users = $this->dataFixturesContext->getUsers();
    $users = [];
    /** @var User $user */
    foreach ($stored_users as $user) {
      $result = [
        'id' => $user->getId(),
        'username' => $user->getUsername(),
        'email' => $user->getEmail(),
        'projects' => $user->getProjects()->count(),
        'followers' => $user->getFollowers()->count(),
        'following' => $user->getFollowing()->count(),
      ];
      $users[] = $result;
    }

    return $users;
  }

  private function checkProjectFieldsValue(array|\ArrayAccess $project, string $key): bool
  {
    $fields = [
      'id' => static function ($id): void {
        Assert::assertIsString($id, 'id is not a string!');
        Assert::assertMatchesRegularExpression('/^[a-zA-Z0-9-]+$/', $id, 'id is not in the correct format!');
      },
      'name' => static function ($name): void {
        Assert::assertIsString($name, 'Name is not a string!');
      },
      'author' => static function ($author): void {
        Assert::assertIsString($author, 'Author is not a string!');
      },
      'author_id' => static function ($author_id): void {
        Assert::assertIsString($author_id, 'author_id is not a string!');
        Assert::assertMatchesRegularExpression('/^[a-zA-Z0-9-]+$/', $author_id, 'author_id is not in the correct format!');
      },
      'description' => static function ($description): void {
        Assert::assertIsString($description, 'Description is not a string!');
      },
      'credits' => static function ($description): void {
        Assert::assertIsString($description, 'Credits is not a string!');
      },
      'version' => static function ($version): void {
        Assert::assertIsString($version, 'Version is not a string!');
        Assert::assertMatchesRegularExpression('/\d\.\d\.\d/', $version, 'Version is not in the correct format!');
      },
      'views' => static function ($views): void {
        Assert::assertIsInt($views, 'Views is not an integer!');
      },
      'downloads' => static function ($downloads): void {
        Assert::assertIsInt($downloads, 'Downloads is not an integer!');
      },
      'reactions' => static function ($reactions): void {
        Assert::assertIsInt($reactions, 'Reactions is not an integer!');
      },
      'comments' => static function ($comments): void {
        Assert::assertIsInt($comments, 'Comments is not an integer!');
      },
      'private' => static function ($private): void {
        Assert::assertIsBool($private, 'Private is not a boolean!');
      },
      'flavor' => static function ($flavor): void {
        Assert::assertIsString($flavor, 'Flavor is not a string!');
      },
      'tags' => static function ($tags): void {
        Assert::assertIsArray($tags, 'Tags is not an array!');
      },
      'extensions' => static function ($extensions): void {
        Assert::assertIsArray($extensions, 'Extensions is not an array!');
      },
      'uploaded_at' => static function ($uploaded_at): void {
        Assert::assertIsString($uploaded_at, 'uploaded_at is not a string!');
        Assert::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $uploaded_at, 'uploaded_at is not in ISO 8601 format!');
      },
      'uploaded_string' => static function ($uploaded_string): void {
        Assert::assertIsString($uploaded_string, 'uploaded_string is not a string!');
      },
      'screenshot' => static function ($screenshot): void {
        // ImageVariants object, or null when the project has no screenshot yet.
        Assert::assertTrue(null === $screenshot || is_array($screenshot), 'screenshot must be null or an ImageVariants object');
        if (null !== $screenshot) {
          Assert::assertArrayHasKey('thumb', $screenshot);
          Assert::assertArrayHasKey('card', $screenshot);
          Assert::assertArrayHasKey('detail', $screenshot);
        }
      },
      'project_url' => static function ($project_url): void {
        Assert::assertIsString($project_url);
        Assert::assertMatchesRegularExpression(
          '/http:\/\/localhost\/app\/project\/[a-zA-Z0-9-]+/',
          $project_url,
          'project_url is not a valid URL!'
        );
      },
      'download_url' => static function ($download_url): void {
        Assert::assertIsString($download_url);
        Assert::assertMatchesRegularExpression(
          '/http:\/\/localhost\/api\/projects\/([a-zA-Z0-9-]+)\/catrobat/',
          $download_url,
          'download_url is not a valid URL!'
        );
      },
      'filesize' => static function ($filesize): void {
        Assert::assertEquals(is_float($filesize) || is_int($filesize), true, 'Filesize is not a number!');
      },
      'not_for_kids' => static function ($not_for_kids): void {
        Assert::assertIsInt($not_for_kids, 'not_for_kids is not an integer! '.$not_for_kids);
        Assert::assertContains($not_for_kids, [0, 1, 2], 'not_for_kids is not 0 or 1 or 2! '.$not_for_kids);
      },
      'retention_days' => static function ($retention_days): void {
        Assert::assertIsInt($retention_days, 'retention_days is not an integer!');
      },
      'retention_expiry' => static function ($retention_expiry): void {
        Assert::assertTrue(is_null($retention_expiry) || is_string($retention_expiry), 'retention_expiry must be null or a string!');
      },
    ];

    Assert::assertArrayHasKey($key, $fields, sprintf('Key \'%s\' not found in fields array of checkProjectFieldsValue', $key));
    call_user_func($fields[$key], $project[$key]);

    return true;
  }

  private function checkFeaturedProjectFieldsValue(array $project, string $key): bool
  {
    $fields = [
      'id' => static function ($id): void {
        Assert::assertIsString($id);
        Assert::assertMatchesRegularExpression('/^[a-zA-Z0-9-]+$/', $id, 'id');
      },
      'name' => static function ($name): void {
        Assert::assertIsString($name);
      },
      'author' => static function ($author): void {
        Assert::assertIsString($author);
      },
      'project_id' => static function ($project_id): void {
        Assert::assertIsString($project_id);
        Assert::assertMatchesRegularExpression('/^[a-zA-Z0-9-]+$/', $project_id, 'project_id');
      },
      'project_url' => static function ($project_url): void {
        Assert::assertIsString($project_url);
        Assert::assertMatchesRegularExpression('/http:\/\/localhost\/app\/project\/[a-zA-Z0-9-]+$/', $project_url);
      },
      'url' => static function ($url): void {
        Assert::assertIsString($url);
        Assert::assertNotFalse(filter_var($url, FILTER_VALIDATE_URL));
      },
      'featured_image' => static function ($featured_image): void {
        // ImageVariants object, or null before the banner has been (re)uploaded.
        Assert::assertTrue(null === $featured_image || is_array($featured_image));
        if (null !== $featured_image) {
          Assert::assertArrayHasKey('thumb', $featured_image);
          Assert::assertArrayHasKey('card', $featured_image);
          Assert::assertArrayHasKey('detail', $featured_image);
        }
      },
    ];

    Assert::assertArrayHasKey($key, $fields);
    call_user_func($fields[$key], $project[$key]);

    return true;
  }

  private function checkMediaFileFieldsValue(array $project, string $key): bool
  {
    $fields = [
      'id' => static function ($id): void {
        Assert::assertIsInt($id);
      },
      'name' => static function ($name): void {
        Assert::assertIsString($name);
      },
      'flavor' => static function ($flavor): void {
        Assert::assertIsString($flavor);
      },
      'packages' => static function ($package): void {
        Assert::assertIsArray($package);
      },
      'category' => static function ($category): void {
        Assert::assertIsString($category);
      },
      'author' => static function ($author): void {
        Assert::assertIsString($author);
      },
      'extension' => static function ($extension): void {
        Assert::assertIsString($extension);
      },
      'download_url' => static function ($download_url): void {
        Assert::assertIsString($download_url);
        Assert::assertMatchesRegularExpression('/http:\/\/localhost\/app\/download-media\/[a-zA-Z0-9-]+/',
          $download_url, 'download_url');
      },
      'size' => static function ($size): void {
        Assert::assertIsInt($size);
      },
      'file_type' => static function ($file_type): void {
        Assert::assertIsString($file_type);
        Assert::assertTrue(in_array($file_type, ['project', 'image', 'sound', 'other'], true));
      },
    ];

    Assert::assertArrayHasKey($key, $fields);
    call_user_func($fields[$key], $project[$key]);

    return true;
  }

  private function checkUserFieldsValue(array $user, string $key): bool
  {
    $fields = [
      'id' => static function ($id): void {
        Assert::assertIsString($id);
        Assert::assertMatchesRegularExpression('/^[a-zA-Z0-9-]+$/', $id, 'id');
      },
      'username' => static function ($username): void {
        Assert::assertIsString($username);
      },
      'email' => static function ($email): void {
        Assert::assertIsString($email);
      },
      'avatar' => static function ($avatar): void {
        // ImageVariants object, or null when the user has no filesystem-backed avatar yet.
        Assert::assertTrue(null === $avatar || is_array($avatar), 'avatar must be null or an ImageVariants object');
        if (null !== $avatar) {
          Assert::assertArrayHasKey('thumb', $avatar);
          Assert::assertArrayHasKey('card', $avatar);
          Assert::assertArrayHasKey('detail', $avatar);
        }
      },
      'about' => static function ($about): void {
        Assert::assertIsString($about);
      },
      'currently_working_on' => static function ($currentlyWorkingOn): void {
        Assert::assertIsString($currentlyWorkingOn);
      },
      'projects' => static function ($projects): void {
        Assert::assertIsInt($projects);
      },
      'followers' => static function ($followers): void {
        Assert::assertIsInt($followers);
      },
      'following' => static function ($following): void {
        Assert::assertIsInt($following);
      },
      'is_verified' => static function ($is_verified): void {
        Assert::assertIsBool($is_verified);
      },
      'scratch_username' => static function ($scratch_username): void {
        Assert::assertTrue(null === $scratch_username || is_string($scratch_username));
      },
      'is_followed_by_viewer' => static function ($is_followed_by_viewer): void {
        Assert::assertTrue(null === $is_followed_by_viewer || is_bool($is_followed_by_viewer));
      },
    ];

    Assert::assertArrayHasKey($key, $fields);
    call_user_func($fields[$key], $user[$key]);

    return true;
  }

  private function checkSurveyFieldsValue(array $user, string $key): bool
  {
    $fields = [
      'url' => static function ($username): void {
        Assert::assertIsString($username);
      },
    ];

    Assert::assertArrayHasKey($key, $fields);
    call_user_func($fields[$key], $user[$key]);

    return true;
  }

  // --------------------------------------------------------------------------------------------------------------------
  //  Upload Request process
  // --------------------------------------------------------------------------------------------------------------------
  /**
   * Uploads a Catrobat Project.
   *
   * @param string    $file       The Catrobat file to be uploaded
   * @param User|null $user       The uploader
   * @param string    $desired_id Specify, if the uploaded project should get a desired id
   *
   * @throws \Exception when an error while uploading occurs
   */
  private function uploadProject(string $file, ?User $user = null, string $desired_id = ''): void
  {
    if (null === $user) {
      if (null !== $this->username) {
        /** @var User $user */
        $user = $this->getUserManager()->findUserByUsername($this->username);
      } else {
        $user = $this->getUserDataFixtures()->getDefaultUser();
      }
    }

    // overwrite id if desired
    if ('' !== $desired_id) {
      MyUuidGenerator::setNextValue($desired_id);
    }

    try {
      $file = new UploadedFile($file, basename($file));
    } catch (\Exception $exception) {
      throw new \Exception('File to upload does not exist: '.$exception->getMessage(), $exception->getCode(), $exception);
    }

    $this->request_headers['CONTENT_TYPE'] = 'multipart/form-data';
    $this->request_headers['HTTP_ACCEPT'] = 'application/json';
    $this->request_files['file'] = $file;
    $this->iHaveAParameterWithTheMdChecksumOfTheUploadFile('checksum');
    $this->iUseAValidJwtBearerTokenFor($user->getUsername());
    $this->iRequestWith('POST', '/api/projects');
    // A later request in the same scenario must not resend the file (the kernel browser cannot serialize it).
    $this->request_files = [];
  }

  /**
   * Returns the ID of the last uploaded project. The ID is retrieved from the last received response.
   *
   * @return string the ID of the last uploaded project or null if not available
   *
   * @throws \JsonException
   */
  private function getIDOfLastUploadedProject(): string
  {
    $json = json_decode($this->getResponseContent(), true, 512, JSON_THROW_ON_ERROR);

    return $json['id'];
  }

  private function iUseTheUserAgent(string $user_agent): void
  {
    $this->request_headers['HTTP_USER_AGENT'] = $user_agent;
  }

  private function iUseTheUserAgentParameterized(string $lang_version, string $flavor, string $app_version,
    string $build_type, string $theme = Flavor::POCKETCODE): void
  {
    // see org.catrobat.catroid.ui.WebViewActivity
    $platform = 'Android';
    $user_agent = 'Catrobat/'.$lang_version.' '.$flavor.'/'.$app_version.' Platform/'.$platform.
      ' BuildType/'.$build_type.' Theme/'.$theme;
    $this->iUseTheUserAgent($user_agent);
  }

  private function assertProjectsEqual(array $stored_project, array $returned_project): void
  {
    Assert::assertNotEmpty($stored_project);
    Assert::assertNotEmpty($returned_project);
    foreach ($this->default_project_structure as $key) {
      if (array_key_exists($key, $stored_project)) {
        Assert::assertEquals($stored_project[$key], $returned_project[$key]);
      } elseif ('screenshot' === $key) {
        // screenshot is an ImageVariants object (or null for brand-new projects).
        Assert::assertTrue(
          null === $returned_project['screenshot'] || is_array($returned_project['screenshot']),
          'screenshot must be null or an ImageVariants object'
        );
      }
    }
  }

  private function assertUsersEqual(array $stored_user, array $returned_user): void
  {
    Assert::assertNotEmpty($stored_user);
    Assert::assertNotEmpty($returned_user);
    foreach ($this->default_user_structure as $key) {
      Assert::assertEquals($stored_user[$key], $returned_user[$key]);
    }
  }

  private function testExampleProjectStructure(array $stored_project, array $example_project): void
  {
    Assert::assertNotEmpty($stored_project);
    Assert::assertNotEmpty($example_project);
    foreach ($this->default_project_structure as $key) {
      if (array_key_exists($key, $stored_project)) {
        Assert::assertEquals($stored_project[$key], $example_project[$key]);
      } elseif ('screenshot' === $key) {
        // Example projects currently expose null until FeaturedBanner / example images
        // are routed through the variant generator (tracked as a follow-up to #6628).
        Assert::assertNull($example_project['screenshot'] ?? null);
      }
    }
  }
}
