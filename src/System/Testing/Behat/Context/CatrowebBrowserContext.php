<?php

declare(strict_types=1);

namespace App\System\Testing\Behat\Context;

use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\RecommenderSystem\UserLikeSimilarityRelation;
use App\DB\Entity\User\RecommenderSystem\UserRemixSimilarityRelation;
use App\Security\Authentication\VerifyEmail;
use Behat\Gherkin\Node\TableNode;
use Behat\Mink\Exception\ElementNotFoundException;
use Behat\Mink\Exception\ExpectationException;
use Behat\Mink\Exception\ResponseTextException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTEncodeFailureException;
use PHPUnit\Framework\Assert;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouterInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * Class CatrowebBrowserContext.
 *
 * Extends the basic browser utilities with Catroweb specific actions.
 */
class CatrowebBrowserContext extends BrowserContext
{
  private ?string $remembered_bearer = null;
  private ?string $remembered_refresh = null;

  #[\Behat\Step\Given('I remember my authentication cookies')]
  public function iRememberMyAuthenticationCookies(): void
  {
    $this->remembered_bearer = $this->getSession()->getCookie('BEARER');
    $this->remembered_refresh = $this->getSession()->getCookie('REFRESH_TOKEN');
    Assert::assertNotEmpty($this->remembered_bearer);
    Assert::assertNotEmpty($this->remembered_refresh);
  }

  #[\Behat\Step\Then('my authentication cookies should both be rotated')]
  public function authenticationCookiesShouldBothBeRotated(): void
  {
    Assert::assertNotEmpty($this->getSession()->getCookie('BEARER'));
    Assert::assertNotEmpty($this->getSession()->getCookie('REFRESH_TOKEN'));
    Assert::assertNotSame($this->remembered_bearer, $this->getSession()->getCookie('BEARER'));
    Assert::assertNotSame($this->remembered_refresh, $this->getSession()->getCookie('REFRESH_TOKEN'));
  }

  #[\Behat\Step\Then('the raw-origin file :legacy is denied while :authorized is served as :mime')]
  public function rawOriginProjectFileIsDenied(string $legacy, string $authorized, string $mime): void
  {
    $base_url = $this->getMinkParameter('base_url');
    Assert::assertIsString($base_url);
    Assert::assertStringStartsWith('/', $legacy);
    $origin = Request::create($base_url)->getSchemeAndHttpHost();
    $client = HttpClient::create(['max_redirects' => 0, 'timeout' => 10]);
    // These are network requests to the real web server, never the in-memory API kernel.
    $allowed = $client->request('GET', $this->locatePath($authorized));
    Assert::assertSame(200, $allowed->getStatusCode());
    Assert::assertSame($mime, $allowed->getHeaders(false)['content-type'][0] ?? null);
    $file_bytes = $allowed->getContent(false);
    Assert::assertNotEmpty($file_bytes);

    // Deliberately omit the front controller: otherwise Symfony's empty 404 masks the web server routing.
    $raw_url = $origin.$legacy;
    $denied = $client->request('GET', $raw_url);
    Assert::assertSame(404, $denied->getStatusCode());
    Assert::assertSame($raw_url, $denied->getInfo('url'));
    foreach ([$allowed, $denied] as $response) {
      $cache_control = strtolower(implode(',', $response->getHeaders(false)['cache-control'] ?? []));
      Assert::assertStringContainsString('private', $cache_control);
      Assert::assertStringContainsString('no-store', $cache_control);
      Assert::assertStringNotContainsString('public', $cache_control);
      Assert::assertStringNotContainsString('max-age', $cache_control);
    }
    $denied_bytes = $denied->getContent(false);
    Assert::assertNotSame($file_bytes, $denied_bytes);
    Assert::assertStringNotContainsString($file_bytes, $denied_bytes);
    Assert::assertFalse(str_starts_with($denied_bytes, "\x89PNG") || str_starts_with($denied_bytes, "PK\x03\x04"));
  }

  final public const string AVATAR_DIR = './tests/TestData/DataFixtures/AvatarImages/';

  final public const string ALREADY_IN_DB_USER = 'AlreadyinDB';

  protected bool $use_real_oauth_javascript_code = false;

  protected ?Project $my_project = null;

  // -------------------------------------------------------------------------------------------------------------------
  //  Initialization
  // -------------------------------------------------------------------------------------------------------------------

  /**
   * Initializes context with parameters from behat.dist.php.
   */
  public function __construct(KernelInterface $kernel)
  {
    parent::__construct($kernel);
    setlocale(LC_ALL, 'en');
  }

  // -------------------------------------------------------------------------------------------------------------------
  //  Hook
  // -------------------------------------------------------------------------------------------------------------------
  // --------------------------------------------------------------------------------------------------------------------
  //  Authentication
  // --------------------------------------------------------------------------------------------------------------------
  /**
   * Opens the reset link a user would receive by e-mail, without going through the mailer.
   */
  #[\Behat\Step\When('/^I open the password reset link for "([^"]*)"$/')]
  public function iOpenThePasswordResetLinkFor(string $username): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertNotNull($user, 'Unknown user: '.$username);

    $helper = $this->getSymfonyService(ResetPasswordHelperInterface::class);
    Assert::assertInstanceOf(ResetPasswordHelperInterface::class, $helper);
    $token = $helper->generateResetToken($user)->getToken();

    $this->visit('/app/reset-password/reset/'.$token);
  }

  /**
   * Opens the verification link a user would receive by e-mail, without going through the mailer.
   */
  #[\Behat\Step\When('/^I open the email verification link for "([^"]*)"$/')]
  public function iOpenTheEmailVerificationLinkFor(string $username): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertNotNull($user, 'Unknown user: '.$username);

    $verify_email = $this->getSymfonyService(VerifyEmail::class);
    Assert::assertInstanceOf(VerifyEmail::class, $verify_email);

    $this->openSignedUrl(static fn (): string => (string) $verify_email->init($user)->getContext()['signedUrl']);
  }

  /**
   * Opens the consent link a parent would receive by e-mail, without going through the mailer.
   */
  #[\Behat\Step\When('/^I open the parental consent link for "([^"]*)"$/')]
  public function iOpenTheParentalConsentLinkFor(string $username): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertNotNull($user, 'Unknown user: '.$username);

    $verify_email_helper = $this->getSymfonyService(VerifyEmailHelperInterface::class);
    Assert::assertInstanceOf(VerifyEmailHelperInterface::class, $verify_email_helper);

    $this->openSignedUrl(static fn (): string => $verify_email_helper->generateSignature(
      'parental_consent_confirm',
      (string) $user->getId(),
      (string) $user->getParentEmail(),
      ['theme' => 'app', 'id' => (string) $user->getId()]
    )->getSignedUrl());
  }

  /**
   * Opens the management link of the parent portal a parent would receive by e-mail, without going through the mailer.
   */
  #[\Behat\Step\When('/^I open the parent management link for "([^"]*)"$/')]
  public function iOpenTheParentManagementLinkFor(string $parent_email): void
  {
    $verify_email_helper = $this->getSymfonyService(VerifyEmailHelperInterface::class);
    Assert::assertInstanceOf(VerifyEmailHelperInterface::class, $verify_email_helper);

    $this->openSignedUrl(static fn (): string => $verify_email_helper->generateSignature(
      'parent_management',
      'parent',
      $parent_email,
      ['theme' => 'app', 'email' => $parent_email]
    )->getSignedUrl());
  }

  #[\Behat\Step\When('I accept the confirmation dialogs')]
  public function iAcceptTheConfirmationDialogs(): void
  {
    $this->getSession()->executeScript('window.confirm = () => true;');
  }

  #[\Behat\Step\Given('/^the parent email of "([^"]*)" is changed to "([^"]*)"$/')]
  public function theParentEmailOfIsChangedTo(string $username, string $parent_email): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    Assert::assertNotNull($user, 'Unknown user: '.$username);

    $user->setParentEmail($parent_email);
    $this->getUserManager()->updateUser($user);
  }

  /**
   * The signature covers the whole absolute URL, so the URL is signed for the address the browser will open
   * (host and the test front controller), and opened unchanged.
   *
   * @param callable(): string $create_signed_url
   */
  private function openSignedUrl(callable $create_signed_url): void
  {
    $router = $this->getSymfonyService(RouterInterface::class);
    Assert::assertInstanceOf(RouterInterface::class, $router);

    $base_url = $this->getMinkParameter('base_url');
    Assert::assertIsString($base_url);
    $base = Request::create($base_url);
    $context = $router->getContext();
    $original = clone $context;
    $context->setScheme($base->getScheme())->setHost($base->getHost())->setHttpPort((int) ($base->getPort() ?? 80))
      ->setBaseUrl(rtrim($base->getPathInfo(), '/'))
    ;
    try {
      $signed_url = $create_signed_url();
    } finally {
      $router->setContext($original);
    }

    $this->getSession()->visit($signed_url);
  }

  #[\Behat\Step\Given('/^I( [^"]*)? log in as "([^"]*)" with the password "([^"]*)"$/')]
  #[\Behat\Step\Given('/^I( [^"]*)? log in as "([^"]*)"$/')]
  public function iAmLoggedInAsWithThePassword(string $try_to, string $username, string $password = '123456'): void
  {
    $this->visit('/app/login');
    $this->iWaitForThePageToBeLoaded();
    // The login form renders the username field as an @material/web custom element
    // (md-filled-text-field id="username" name="_username") whose native <input> lives in the
    // shadow DOM, so Mink's findField('_username') cannot see it. Detect the host element via CSS.
    $username_field = $this->getSession()->getPage()->find('css', '#username, [name="_username"]');
    if (null === $username_field) {
      $this->getUserDataFixtures()->setCurrentUserByUsername($username);

      return;
    }

    $this->fillField('_username', $username);
    $this->fillField('_password', $password);
    $this->pressButton('Login');
    $this->iWaitForThePageToBeLoaded();
    if ('try to' === $try_to) {
      $this->assertPageNotContainsText('Your password or username was incorrect');
    }

    $this->getUserDataFixtures()->setCurrentUserByUsername($username);
  }

  #[\Behat\Step\When('/^I logout$/')]
  public function iLogout(): void
  {
    $this->assertElementOnPage('#btn-logout');
    $this->getSession()->getPage()->find('css', '#btn-logout')->click();
    $this->getUserDataFixtures()->setCurrentUser(null);
  }

  /**
   * @throws ExpectationException
   * @throws ExpectationException
   */
  #[\Behat\Step\Then('/^I should be logged (in|out)$/')]
  public function iShouldBeLogged(string $arg1): void
  {
    if ('in' === $arg1) {
      $this->assertPageNotContainsText('Your password or username was incorrect.');
      $this->getSession()->wait(2_000, 'window.location.href.search("login") == -1');
      $this->cookieShouldExist('BEARER');
    }

    if ('out' === $arg1) {
      $this->getSession()->wait(1_000, 'window.location.href.search("profile") == -1');
      $this->cookieShouldNotExist('BEARER');
    }
  }

  #[\Behat\Step\Given('/^I use a (debug|release) build of the Catroid app$/')]
  public function iUseASpecificBuildTypeOfCatroidApp(string $build_type): void
  {
    $this->iUseTheUserAgentParameterized('0.998', Flavor::POCKETCODE, '0.9.60', $build_type);
  }

  #[\Behat\Step\Given('/^I use an ios app$/')]
  public function iUseAnIOSApp(): void
  {
    // see org.catrobat.catroid.ui.WebViewActivity
    $platform = 'iPhone';
    $user_agent = ' Platform/'.$platform;
    $this->iUseTheUserAgent($user_agent);
  }

  // --------------------------------------------------------------------------------------------------------------------
  //  Everything -> ToDo CleanUp
  // --------------------------------------------------------------------------------------------------------------------
  #[\Behat\Step\Given('/^I set the cookie "([^"]+)" to "([^"]*)"$/')]
  public function iSetTheCookie(string $cookie_name, string $cookie_value): void
  {
    if ('NULL' === $cookie_value) {
      $cookie_value = null;
    }

    $this->getSession()->setCookie($cookie_name, $cookie_value);
  }

  /**
   * @throws ExpectationException
   */
  #[\Behat\Step\Given('/^cookie "([^"]+)" should exist"$/')]
  public function cookieShouldExist(string $cookie_name): void
  {
    $this->assertSession()->cookieExists($cookie_name);
  }

  #[\Behat\Step\Given('/^cookie "([^"]+)" should not exist"$/')]
  public function cookieShouldNotExist(string $cookie_name): void
  {
    $cookie = $this->getSession()->getCookie($cookie_name);
    Assert::assertNull($cookie);
  }

  /**
   * @throws ExpectationException
   */
  #[\Behat\Step\Given('/^cookie "([^"]+)" with value "([^"]*)" should exist"$/')]
  public function cookieWithValueShouldExist(string $cookie_name, string $cookie_value): void
  {
    $this->cookieShouldExist($cookie_name);
    $cookie = $this->getSession()->getCookie($cookie_name);
    if (null !== $cookie) {
      $this->assertSession()->cookieEquals($cookie_name, $cookie_value);
    }
  }

  #[\Behat\Step\When('/^I open the menu$/')]
  public function iOpenTheMenu(): void
  {
    $sidebar_open = $this->getSession()->getPage()->find('css', '#sidebar')->isVisible();
    if (!$sidebar_open) {
      $this->getSession()->getPage()->find('css', '#top-app-bar__btn-sidebar-toggle')->click();
    }

    $this->iWaitForAjaxToFinish();
  }

  #[\Behat\Step\Then('/^I should see (\d+) "([^"]*)"$/')]
  public function iShouldSeeNumberOfElements(string $element_count, string $css_selector): void
  {
    $elements = $this->getSession()->getPage()->findAll('css', $css_selector);
    $count = 0;
    foreach ($elements as $element) {
      if ($element->isVisible()) {
        ++$count;
      }
    }

    Assert::assertEquals($element_count, $count);
  }

  #[\Behat\Step\Then('/^I should see a node with id "([^"]*)" having name "([^"]*)" and username "([^"]*)"$/')]
  public function iShouldSeeANodeWithNameAndUsername(string $node_id, string $expected_node_name, string $expected_username): void
  {
    /** @var array $result */
    $result = $this->getSession()->evaluateScript(
      "return { nodeName: RemixGraph.getInstance().getNodes().get('".$node_id."').name,
                     username: RemixGraph.getInstance().getNodes().get('".$node_id."').username };"
    );
    $actual_node_name = is_array($result['nodeName']) ? implode('', $result['nodeName']) : $result['nodeName'];
    $actual_username = $result['username'];
    Assert::assertEquals($expected_node_name, $actual_node_name);
    Assert::assertEquals($expected_username, $actual_username);
  }

  #[\Behat\Step\Then('/^I should see an unavailable node with id "([^"]*)"$/')]
  public function iShouldSeeAnUnavailableNodeWithId(string $node_id): void
  {
    /** @var array $result */
    $result = $this->getSession()->evaluateScript(
      'return RemixGraph.getInstance().getNodes().get("'.$node_id.'");'
    );

    Assert::assertTrue(isset($result['id']));
    Assert::assertEquals($node_id, $result['id']);
    Assert::assertFalse(isset($result['name']));
    Assert::assertFalse(isset($result['username']));
  }

  #[\Behat\Step\Then('/^I should see an edge from "([^"]*)" to "([^"]*)"$/')]
  public function iShouldSeeAnEdgeFromTo(string $from_id, string $to_id): void
  {
    /** @var array $result */
    $result = $this->getSession()->evaluateScript(
      "return RemixGraph.getInstance().getEdges().get().filter(
        function (edge) { return edge.from === '".$from_id."' && edge.to === '".$to_id."'; }
      );"
    );
    Assert::assertCount(1, $result);
    Assert::assertEquals($from_id, $result[0]['from']);
    Assert::assertEquals($to_id, $result[0]['to']);
  }

  #[\Behat\Step\Given('I enter :value into the :fieldName field')]
  public function iEnterValueIntoNamedField(string $value, string $fieldName): void
  {
    $field = $this->getSession()->getPage()->findField($fieldName);
    $field->setValue($value);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\When('/^I select option (\d+) from the dropdown "([^"]*)"$/')]
  public function selectOptionFromDropdown(int $index, string $dropdownId): void
  {
    $session = $this->getSession();
    $element = $session->getPage()->find('css', '#'.$dropdownId);

    if (!$element) {
      throw new \Exception('Dropdown element not found');
    }

    $options = $element->findAll('css', 'option');

    $options[$index - 1]->click();
  }

  /**
   * Note: Due to limitations with the ChromeDriver (CDP-based) window switching,
   * this method constructs the preview URL from the current form and navigates
   * to it directly in the current window.
   */
  #[\Behat\Step\When('/^I switch to the new tab to preview the mail$/')]
  public function iSwitchToNewTab(): void
  {
    $page = $this->getSession()->getPage();

    // Get form field values to construct the preview URL
    $username = $page->findById('username')?->getValue() ?? '';
    $subject = $page->findById('subject')?->getValue() ?? '';
    $title = $page->findById('title')?->getValue() ?? '';
    $message = $page->findById('message-content')?->getValue() ?? '';
    $template = $page->findById('template-select')?->getValue() ?? '';

    // Construct the preview URL
    $previewUrl = sprintf(
      'preview?username=%s&subject=%s&title=%s&message=%s&template=%s',
      rawurlencode(\is_string($username) ? $username : ''),
      rawurlencode(\is_string($subject) ? $subject : ''),
      rawurlencode(\is_string($title) ? $title : ''),
      rawurlencode(\is_string($message) ? $message : ''),
      rawurlencode(\is_string($template) ? $template : '')
    );

    // Navigate to the preview URL in the current window
    $baseUrl = $this->getSession()->getCurrentUrl();
    // Replace 'list' with the preview path
    $fullUrl = preg_replace('/list$/', $previewUrl, $baseUrl);

    if (null === $fullUrl || $fullUrl === $baseUrl) {
      throw new \RuntimeException('Could not construct preview URL from current page');
    }

    $this->getSession()->visit($fullUrl);
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the featured slider$/')]
  public function iShouldSeeTheFeaturedSlider(): void
  {
    $this->iWaitForTheElementToBeVisible('#feature-slider');
    Assert::assertTrue($this->getSession()->getPage()->findById('feature-slider')->isVisible());
  }

  /**
   * @throws ExpectationException
   */
  #[\Behat\Step\Then('/^the selected language should be "([^"]*)"$/')]
  #[\Behat\Step\Given('/^the selected language is "([^"]*)"$/')]
  public function theSelectedLanguageShouldBe(string $arg1): void
  {
    switch ($arg1) {
      case 'English':
        $cookie = $this->getSession()->getCookie('hl');
        if (!empty($cookie)) {
          $this->assertSession()->cookieEquals('hl', 'en');
        }

        break;

      case 'Deutsch':
        $this->assertSession()->cookieEquals('hl', 'de_DE');
        break;

      case 'French':
        $this->assertSession()->cookieEquals('hl', 'fr_FR');
        break;

      default:
        throw new \InvalidArgumentException('Invalid language: '.$arg1);
    }
  }

  #[\Behat\Step\Then('/^I switch the language to "([^"]*)"$/')]
  public function iSwitchTheLanguageTo(string $arg1): void
  {
    match ($arg1) {
      'English' => $this->getSession()->setCookie('hl', 'en'),
      'Deutsch' => $this->getSession()->setCookie('hl', 'de_DE'),
      'Russisch' => $this->getSession()->setCookie('hl', 'ru_RU'),
      'French' => $this->getSession()->setCookie('hl', 'fr_FR'),
      'Italian' => $this->getSession()->setCookie('hl', 'it_IT'),
      'Arabic' => $this->getSession()->setCookie('hl', 'ar_SA'),
      default => throw new \InvalidArgumentException('Invalid language: '.$arg1),
    };
    $this->reload();
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\Then('/^I click on the first "([^"]*)" button$/')]
  public function iClickOnTheFirstButton(string $arg1): void
  {
    $this->assertSession()->elementExists('css', $arg1);

    $this
      ->getSession()
      ->getPage()
      ->find('css', $arg1)
      ->click()
    ;
    $this->getSession()->wait(500);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I click on the column with the name "([^"]*)"$/')]
  public function iClickOnTheColumnName(string $arg1): void
  {
    $page = $this->getSession()->getPage();
    switch ($arg1) {
      case 'Name':
      case 'Views':
      case 'Downloads':
      case 'Upload Time':
      case 'Id':
        $page
          ->find('xpath', '//table/thead/tr/th/a[contains(text(),"'.$arg1.'")]')
          ->click()
        ;
        break;
      case 'Word':
        $page
          ->find('xpath', '//div[1]/div/section[2]/div[2]/div/form/div/div[1]/table/thead/tr/th[3]/a')
          ->click()
        ;
        break;
      case 'Clicked At':
        $page
          ->find('xpath', '//div/div/section[2]/div[2]/div/div/div[1]/table/thead/tr/th[9]/a')
          ->click()
        ;
        break;
      case \Locale::class:
        $page
          ->find('xpath', '//div/div/section[2]/div[2]/div/div/div[1]/table/thead/tr/th[10]/a')
          ->click()
        ;
        break;
      case 'Type':
        $page
          ->find('xpath', '//div/div/section[2]/div[2]/div/div/div[1]/table/thead/tr/th[2]/a')
          ->click()
        ;
        break;
      case 'Tag':
        $page
          ->find('xpath', '//div/div/section[2]/div[2]/div/div/div[1]/table/thead/tr/th[7]/a')
          ->click()
        ;
        break;
      case 'User Agent':
        $page
          ->find('xpath', '//div/div/section[2]/div[2]/div/div/div[1]/table/thead/tr/th[11]/a')
          ->click()
        ;
        break;
      case 'Referrer':
        $page
          ->find('xpath', '//div/div/section[2]/div[2]/div/div/div[1]/table/thead/tr/th[12]/a')
          ->click()
        ;
        break;

      default:
        throw new \Exception('Wrong Option');
    }
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I change the visibility of the project number "([^"]*)" in the list to "([^"]*)"$/')]
  public function iChangeTheVisibilityOfTheProject(string $project_number, string $visibility): void
  {
    // /param project_number contains the number of the project position in the list on the admin page
    // /
    $page = $this->getSession()->getPage();

    // /click the visibility button (yes/no)
    $page
      ->find('xpath', '//div[1]/div/section[2]/div[2]/div/div/div[1]/table/tbody/tr['.$project_number.']/td[12]/span')
      ->click()
    ;

    $this->iSelectTheOptionInThePopup($visibility);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I change the visibility of the project number "([^"]*)" in the approve list to "([^"]*)"$/')]
  public function iChangeTheVisibilityOfTheProjectInTheApproveList(string $project_number, string $visibility): void
  {
    // /param project_number contains the number of the project position in the list on the admin page
    // /
    $page = $this->getSession()->getPage();

    // /click the visibility button (yes/no)
    $page
      ->find('xpath', '//div[1]/div/section[2]/div[2]/div/div/div[1]/table/tbody/tr['.$project_number.']/td[5]/span')
      ->click()
    ;

    $this->iSelectTheOptionInThePopup($visibility);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I change the approval of the project number "([^"]*)" in the approve list to "([^"]*)"$/')]
  public function iChangeTheApprovalOfTheProjectInApproveList(string $project_number, string $approved): void
  {
    // /param project_number contains the number of the project position in the list on the admin page
    // /
    $page = $this->getSession()->getPage();
    // /click the visibility button (yes/no)
    $page
      ->find('xpath', '//div[1]/div/section[2]/div[2]/div/div/div[1]/table/tbody/tr['.$project_number.']/td[6]/span')
      ->click()
    ;

    $this->iSelectTheOptionInThePopup($approved);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^I change the flavor of the project number "([^"]*)" in the list to "([^"]*)"$/')]
  public function iChangeTheFlavorOfTheProject(string $project_number, string $flavor): void
  {
    // /param project_number contains the number of the project position in the list on the admin page

    $page = $this->getSession()->getPage();
    // /click the visibility button (yes/no)
    $page
      ->find('xpath', '//div[1]/div/section[2]/div[2]/div/div/div[1]/table/tbody/tr['.$project_number.']/td[5]/span')
      ->click()
    ;
    // click the input on the popup to show yes or no option
    $page
      ->find('css', '.editable-input')
      ->click()
    ;

    match ($flavor) {
      Flavor::POCKETCODE => $page
        ->find('css', 'select.form-control > option:nth-child(1)')
        ->click(),
      Flavor::POCKETALICE => $page
        ->find('css', 'select.form-control > option:nth-child(2)')
        ->click(),
      Flavor::POCKETGALAXY => $page
        ->find('css', 'select.form-control > option:nth-child(3)')
        ->click(),
      Flavor::PHIROCODE => $page
        ->find('css', 'select.form-control > option:nth-child(4)')
        ->click(),
      Flavor::LUNA => $page
        ->find('css', 'select.form-control > option:nth-child(5)')
        ->click(),
      Flavor::CREATE_AT_SCHOOL => $page
        ->find('css', 'select.form-control > option:nth-child(6)')
        ->click(),
      Flavor::EMBROIDERY => $page
        ->find('css', 'select.form-control > option:nth-child(7)')
        ->click(),
      Flavor::ARDUINO => $page
        ->find('css', 'select.form-control > option:nth-child(8)')
        ->click(),
      default => throw new \Exception('Wrong flavor'),
    };

    // click button to confirm the selection
    $page
      ->find('css', 'button.btn-sm:nth-child(1)')
      ->click()
    ;
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\Then('/^I click on the username "([^"]*)"$/')]
  public function iClickOnTheUsername(string $username): void
  {
    $this->assertSession()->elementExists('xpath', "//a[contains(text(),'".$username."')]");

    $page = $this->getSession()->getPage();
    $page
      ->find('xpath', "//a[contains(text(),'".$username."')]")
      ->click()
    ;
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\Then('/^I click on the project name "([^"]*)"$/')]
  public function iClickOnTheProjectName(string $project_name): void
  {
    $this->assertSession()->elementExists('xpath', "//a[contains(text(),'".$project_name."')]");

    $page = $this->getSession()->getPage();
    $page
      ->find('xpath', "//a[contains(text(),'".$project_name."')]")
      ->click()
    ;
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\Then('/^I click on the show button of the project number "([^"]*)" in the list$/')]
  public function iClickOnTheShowButton(string $project_number): void
  {
    $page = $this->getSession()->getPage();
    $xpath = '//table/tbody/tr['.$project_number.']//a[contains(text(),"Show")]';
    $this->assertSession()->elementExists('xpath', $xpath);
    $page->find('xpath', $xpath)->click();
  }

  #[\Behat\Step\Then('/^I click on the show button of project with id "([^"]*)" in the approve list$/')]
  public function iClickOnTheShowButtonInTheApproveList(string $project_id): void
  {
    $page = $this->getSession()->getPage();
    $page->find('xpath', "//a[contains(@href,'/admin/project/approval/".$project_id."/show')]")->click();
  }

  #[\Behat\Step\Then('/^I click on the code view button$/')]
  public function iClickOnTheCodeViewButtonInTheApproveList(): void
  {
    $page = $this->getSession()->getPage();
    $page->findById('code-view')->click();
  }

  #[\Behat\Step\Given('/^I write "([^"]*)" in textbox$/')]
  public function iWriteInTextbox(string $arg1): void
  {
    $textarea = $this->getSession()->getPage()->find('css', '#comment-message');
    Assert::assertNotNull($textarea, 'Textarea not found');
    $textarea->setValue($arg1);
  }

  #[\Behat\Step\Then('/^I click the "([^"]*)" RadioButton$/')]
  public function iClickTheRadiobutton(string $arg1): void
  {
    $page = $this->getSession()->getPage();
    $radioButton = $page->find('css', $arg1);
    $radioButton->click();
  }

  #[\Behat\Step\Then('/^comments or catro notifications should not exist$/')]
  public function commentsOrCatroNotificationsShouldNotExist(): void
  {
    $em = $this->getManager();
    $comments = $em->getRepository(UserComment::class)->findAll();
    $notifications = $em->getRepository(CatroNotification::class)->findAll();
    Assert::assertTrue([] === $comments && [] === $notifications);
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\When('/^(?:|I )attach the avatar "(?P<path>[^"]*)" to "(?P<field>(?:[^"]|\\\")*)"$/')]
  public function attachAvatarToField(string $field, string $path): void
  {
    $field = $this->fixStepArgument($field);
    $this->getSession()->getPage()->attachFileToField($field, realpath(self::AVATAR_DIR.$path) ?: self::AVATAR_DIR.$path);
  }

  /**
   * Lets a small fixture stand in for a file above the real limit.
   */
  #[\Behat\Step\When('I lower the upload size limit of the page to :bytes bytes')]
  public function iLowerTheUploadSizeLimitOfThePageTo(int $bytes): void
  {
    $this->getSession()->executeScript(sprintf("document.querySelector('.project-upload').dataset.maxFileSize = '%d'", $bytes));
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\When('I attach the project file :file to :field')]
  public function iAttachTheProjectFileTo(string $file, string $field): void
  {
    $path = $this->FIXTURES_DIR.$file;
    $this->getSession()->getPage()->attachFileToField($field, realpath($path) ?: $path);
  }

  #[\Behat\Step\Then('/^the avatar img tag should( [^"]*)? have the "([^"]*)" data url$/')]
  public function theAvatarImgTagShouldHaveTheDataUrl(string $not, string $name): void
  {
    $name = trim($name);
    $not = trim($not);

    $pre_source = $this->getSession()->getPage()->find('css', '.profile__basic-info__avatar__img');
    Assert::assertNotNull($pre_source, "Couldn't find .profile__basic-info__avatar__img");
    $source = $pre_source->getAttribute('src') ?? '';
    $source = trim($source, '"');

    switch ($name) {
      case 'logo.png':
        $logoUrl = 'data:image/png;base64,'.base64_encode(file_get_contents(self::AVATAR_DIR.'logo.png') ?: '');
        $isSame = ($source === $logoUrl);
        'not' === $not ? Assert::assertFalse($isSame) : Assert::assertTrue($isSame);
        break;

      case 'fail.tif':
        $failUrl = 'data:image/tiff;base64,'.base64_encode(file_get_contents(self::AVATAR_DIR.'fail.tif') ?: '');
        $isSame = ($source === $failUrl);
        'not' === $not ? Assert::assertFalse($isSame) : Assert::assertTrue($isSame);
        break;

      case 'default':
        $defaultSource = 'images/default/avatar_default-thumb@1x.webp';
        'not' === $not ? Assert::assertStringNotContainsString($defaultSource, $source) : Assert::assertStringContainsString($defaultSource, $source);
        break;

      default:
        throw new \InvalidArgumentException('Invalid image name: '.$name);
    }
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\When('/^I press enter in the search bar$/')]
  public function iPressEnterInTheSearchBar(): void
  {
    // Hacky solution since triggering the submit event is not working
    $arg1 = trim('#top-app-bar__search-form__submit');
    $this->assertSession()->elementExists('css', $arg1);
    $this->getSession()->getPage()->find('css', $arg1)->click();
  }

  #[\Behat\Step\Then('/^I should see media file with id "([^"]*)"$/')]
  public function iShouldSeeMediaFileWithId(string $id): void
  {
    $link = $this->getSession()->getPage()->find('css', '#mediafile-'.$id);
    Assert::assertNotNull($link, 'media file is not visible');
  }

  #[\Behat\Step\Then('/^I should not see media file with id "([^"]*)"$/')]
  public function iShouldNotSeeMediaFileWithId(string $id): void
  {
    $link = $this->getSession()->getPage()->find('css', '#mediafile-'.$id);
    Assert::assertNull($link, 'media file is visible');
  }

  #[\Behat\Step\Then('/^I should see media file with id ([0-9]+) in category "([^"]*)"$/')]
  public function iShouldSeeMediaFileWithIdInCategory(string $id, string $category): void
  {
    $link = $this->getSession()->getPage()
      ->find('css', '[data-name="'.$category.'"]')
      ->find('css', '#mediafile-'.$id)
    ;
    Assert::assertNotNull($link, 'media file is visible in category');
  }

  #[\Behat\Step\Then('/^I should see ([0-9]+) media files? in category "([^"]*)"$/')]
  public function iShouldSeeNumberOfMediaFilesInCategory(string $count, string $category): void
  {
    $elements = $this->getSession()->getPage()
      ->find('css', '[data-name="'.$category.'"]')
      ->findAll('css', '.mediafile')
    ;
    Assert::assertEquals($count, count($elements));
  }

  #[\Behat\Step\When('/^I should see the video available at "([^"]*)"$/')]
  public function iShouldSeeTheVideoAvailableAt(string $url): void
  {
    $page = $this->getSession()->getPage();
    $video = $page->find('css', '.video-container > iframe');
    Assert::assertNotNull($video, 'Video not found!');
    Assert::assertTrue(str_contains((string) $video->getAttribute('src'), $url));
  }

  #[\Behat\Step\Then('/^I should see the slider with the values "([^"]*)"$/')]
  public function iShouldSeeTheSliderWithTheValues(string $values): void
  {
    $this->iWaitForTheElementToBeVisible('#feature-slider');
    $slider_items = explode(',', $values);
    $owl_items = $this->getSession()->getPage()->findAll('css', '.carousel-item a[href]');
    $owl_items_count = count($owl_items);
    Assert::assertEquals($owl_items_count, count($slider_items));

    for ($index = 0; $index < $owl_items_count; ++$index) {
      $url = $slider_items[$index];
      if (!str_starts_with($url, 'http://')) {
        $project = $this->getProjectManager()->findOneByName($url);
        Assert::assertNotNull($project);
        Assert::assertNotNull($project->getId());
        $url = $this->getRouter()->generate('project', ['id' => $project->getId(), 'theme' => Flavor::POCKETCODE]);
      }

      $feature_url = $owl_items[$index]->getAttribute('href');
      Assert::assertStringContainsString($url, (string) $feature_url);
    }
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\When('/^I press on the tag "([^"]*)"$/')]
  public function iPressOnTheTag(string $arg1): void
  {
    $xpath = '//*[@id="tags"]/div/a[normalize-space()="'.$arg1.'"]';
    $this->assertSession()->elementExists('xpath', $xpath);

    $this
      ->getSession()
      ->getPage()
      ->find('xpath', $xpath)
      ->click()
    ;
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\When('/^I press on the extension "([^"]*)"$/')]
  public function iPressOnTheExtension(string $name): void
  {
    $xpath = '//*[@id="extensions"]/div/a[normalize-space()="'.$name.'"]';
    $this->assertSession()->elementExists('xpath', $xpath);

    $this
      ->getSession()
      ->getPage()
      ->find('xpath', $xpath)
      ->click()
    ;
  }

  #[\Behat\Step\Then('/^I click the currently visible search icon$/')]
  public function iClickTheCurrentlyVisibleSearchIcon(): void
  {
    $icon = $this->getSession()->getPage()->findById('top-app-bar__btn-search');
    Assert::assertTrue($icon->isVisible(), 'Tried to click #top-app-bar__btn-search but no visible element was found.');
    $icon->click();
  }

  /**
   * @throws JWTEncodeFailureException
   */
  #[\Behat\Step\Given('I use a valid JWT token for :username')]
  public function iUseAValidJwtTokenFor(string $username): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    $token = $this->getJwtManager()->create($user);
    $this->getSession()->setRequestHeader('Authorization', 'Bearer '.$token);
  }

  /**
   * @throws JWTEncodeFailureException
   */
  #[\Behat\Step\Given('I use a valid BEARER cookie for :username')]
  public function iUseAValidBEARERCookieFor(string $username): void
  {
    $user = $this->getUserManager()->findUserByUsername($username);
    $token = $this->getJwtManager()->create($user);
    $this->getSession()->setCookie('BEARER', $token);
  }

  #[\Behat\Step\Given('I use an invalid JWT authorization header for :username')]
  public function iUseAnInvalidJwtTokenFor(string $username): void
  {
    $token = 'invalidToken';
    $this->getSession()->setRequestHeader('Authorization', 'Bearer '.$token);
  }

  #[\Behat\Step\Given('I use an empty JWT token for :username')]
  public function iUseAnEmptyJwtTokenFor(string $username): void
  {
    $this->getSession()->setRequestHeader('Authorization', '');
  }

  #[\Behat\Step\Given('I have a project zip :project_zip_name')]
  public function iHaveAProjectZip(string $project_zip_name): void
  {
    $filesystem = new Filesystem();
    $original_file = $this->FIXTURES_DIR.$project_zip_name;
    $target_file = sys_get_temp_dir().'/project_generated.catrobat';
    $filesystem->copy($original_file, $target_file, true);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('I have a project')]
  public function iHaveAProject(): void
  {
    $this->generateProjectFileWith([]);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^I am using pocketcode with language version "([^"]*)"$/')]
  public function iAmUsingPocketcodeWithLanguageVersion(string $version): void
  {
    $this->generateProjectFileWith([
      'catrobatLanguageVersion' => $version,
    ]);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('I have an embroidery project')]
  public function iHaveAnEmbroideryProject(): void
  {
    $this->generateProjectFileWith([], true);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Given('/^I am using pocketcode for "([^"]*)" with version "([^"]*)"$/')]
  public function iAmUsingPocketcodeForWithVersion(string $platform, string $version): void
  {
    $this->generateProjectFileWith([
      'platform' => $platform,
      'applicationVersion' => $version,
    ]);
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the reported table:$/')]
  public function shouldSeeReportedTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['#Reported Comments']);
      $this->assertSession()->pageTextContains($user_stat['#Reported Projects']);
      $this->assertSession()->pageTextContains($user_stat['Username']);
      $this->assertSession()->pageTextContains($user_stat['Email']);
    }
  }

  #[\Behat\Step\Then('/^I should see the table with all projects in the following order:$/')]
  public function shouldSeeFollowingTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    $td = $this->getSession()->getPage()->findAll('css', '.table tbody tr');

    $actual_values = [];
    foreach ($td as $value) {
      $actual_values[] = $value->getText();
    }

    Assert::assertEquals(count($actual_values), count($user_stats), 'Wrong number of projects in table');

    $counter = 0;
    foreach ($user_stats as $user_stat) {
      $user_stat = array_filter($user_stat);
      Assert::assertEquals(implode(' ', $user_stat), $actual_values[$counter]);
      ++$counter;
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the example table:$/')]
  public function shouldSeeExampleTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['Id']);
      $this->assertSession()->pageTextContains($user_stat['Project']);
      $this->assertSession()->pageTextContains($user_stat['Flavor']);
      $this->assertSession()->pageTextContains($user_stat['Priority']);
    }
  }

  #[\Behat\Step\Then('/^I should see the following not approved projects:$/')]
  public function seeNotApprovedProjects(TableNode $table): void
  {
    $user_stats = $table->getHash();
    $td = $this->getSession()->getPage()->findAll('css', '.table tbody tr');

    $actual_values = [];
    foreach ($td as $value) {
      $actual_values[] = $value->getText();
    }

    Assert::assertEquals(count($actual_values), count($user_stats), 'Wrong number of projects in table');

    $counter = 0;
    foreach ($user_stats as $user_stat) {
      Assert::assertEquals(implode(' ', $user_stat), $actual_values[$counter]);
      ++$counter;
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the reported projects table:$/')]
  public function seeReportedProjectsTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['Note']);
      $this->assertSession()->pageTextContains($user_stat['State']);
      $this->assertSession()->pageTextContains($user_stat['Category']);
      $this->assertSession()->pageTextContains($user_stat['Reporting User']);
      $this->assertSession()->pageTextContains($user_stat['Project']);
      $this->assertSession()->pageTextContains($user_stat['Project Visible']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the ready maintenance information table:$/')]
  public function seeReadyMaintenanceInformationTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['Feature Name']);
      $this->assertSession()->pageTextContains($user_stat['Active']);
      $this->assertSession()->pageTextContains($user_stat['LTM Code']);
      $this->assertSession()->pageTextContains($user_stat['Maintenance Start']);
      $this->assertSession()->pageTextContains($user_stat['Maintenance End']);
      $this->assertSession()->pageTextContains($user_stat['Additional Information']);
      $this->assertSession()->pageTextContains($user_stat['Icon']);
      $this->assertSession()->pageTextContains($user_stat['Actions']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the survey table:$/')]
  public function seeSurveyTable(TableNode $table): void
  {
    $survey_stats = $table->getHash();
    foreach ($survey_stats as $survey_stat) {
      $this->assertSession()->pageTextContains($survey_stat['Language Code']);
      $this->assertSession()->pageTextContains($survey_stat['Url']);
      $this->assertSession()->pageTextContains($survey_stat['Active']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the achievements table:$/')]
  public function seeAchievementTable(TableNode $table): void
  {
    $this->assertSession()->pageTextContains('Priority');
    $this->assertSession()->pageTextContains('Internal Title');
    $this->assertSession()->pageTextContains('Internal Description');
    $this->assertSession()->pageTextContains('Color');
    $this->assertSession()->pageTextContains('Enabled');
    $this->assertSession()->pageTextContains('Unlocked by');

    $data = $table->getHash();
    foreach ($data as $entry) {
      $this->assertSession()->pageTextContains($entry['Priority']);
      $this->assertSession()->pageTextContains($entry['Internal Title']);
      $this->assertSession()->pageTextContains($entry['Internal Description']);
      $this->assertSession()->pageTextContains($entry['Color']);
      $this->assertSession()->pageTextContains($entry['Enabled']);
      $this->assertSession()->pageTextContains($entry['Unlocked by']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the tags table:$/')]
  public function seeTagsTable(TableNode $table): void
  {
    $this->assertSession()->pageTextContains('Internal Title');
    $this->assertSession()->pageTextContains('Enabled');
    $this->assertSession()->pageTextContains('Projects with tag');

    $data = $table->getHash();
    foreach ($data as $entry) {
      $this->assertSession()->pageTextContains($entry['Internal Title']);
      $this->assertSession()->pageTextContains($entry['Enabled']);
      $this->assertSession()->pageTextContains($entry['Projects with tag']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the extensions table:$/')]
  public function seeExtensionsTable(TableNode $table): void
  {
    $this->assertSession()->pageTextContains('Internal Title');
    $this->assertSession()->pageTextContains('Enabled');
    $this->assertSession()->pageTextContains('Projects with extension');

    $data = $table->getHash();
    foreach ($data as $entry) {
      $this->assertSession()->pageTextContains($entry['Internal Title']);
      $this->assertSession()->pageTextContains($entry['Enabled']);
      $this->assertSession()->pageTextContains($entry['Projects with extension']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the scheduled tasks table:$/')]
  public function seeScheduledTasksTable(TableNode $table): void
  {
    foreach (['Name', 'Lane', 'State', 'Interval', 'Last run', 'Duration', 'Result', 'Next run'] as $header) {
      $this->assertSession()->elementTextContains('css', '#tasks-table thead', $header);
    }

    foreach ($table->getHash() as $row) {
      $this->assertSession()->elementTextContains('css', '#tasks-table', $row['Name']);
      $this->assertSession()->elementTextContains('css', '#tasks-table', $row['Interval']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the media package categories table:$/')]
  public function seeMediaPackageCategoriesTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['Id']);
      $this->assertSession()->pageTextContains($user_stat['Name']);
      $this->assertSession()->pageTextContains($user_stat['Package']);
      $this->assertSession()->pageTextContains($user_stat['Priority']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the media packages table:$/')]
  public function seeMediaPackages(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['name']);
      $this->assertSession()->pageTextContains($user_stat['name_url']);
    }
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the media package files table:$/')]
  public function seeMediaPackageFilesTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['Id']);
      $this->assertSession()->pageTextContains($user_stat['Name']);
      $this->assertSession()->pageTextContains($user_stat['Category']);
      $this->assertSession()->pageTextContains($user_stat['Author']);
      $this->assertSession()->pageTextContains($user_stat['Flavors']);
      $this->assertSession()->pageTextContains($user_stat['Downloads']);
      $this->assertSession()->pageTextContains($user_stat['Active']);
    }
  }

  #[\Behat\Step\Given('/^there is a file "([^"]*)" with size "([^"]*)" bytes in the compressed-folder$/')]
  public function thereIsAFileWithSizeBytesInTheExtractedFolder(string $filename, string $size): void
  {
    $this->generateFileInPath($this->getSymfonyParameter('catrobat.file.storage.dir'),
      $filename, $size);
  }

  #[\Behat\Step\Then('the resources should not contain the unnecessary files')]
  public function theResourcesShouldNotContainTheUnnecessaryFiles(): void
  {
    $files = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($this->EXTRACT_RESOURCES_DIR, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($files as $file) {
      $filename = $file->getFilename();
      Assert::assertStringNotContainsString('remove_me', $filename);
    }
  }

  #[\Behat\Step\Given('/^I am a valid user$/')]
  public function iAmAValidUser(): void
  {
    $this->insertUser([
      'name' => 'BehatGeneratedName',
      'token' => 'BehatGeneratedToken',
      'password' => 'BehatGeneratedPassword',
    ]);
  }

  #[\Behat\Step\Then('/^I should get following like similarities:$/')]
  public function iShouldGetFollowingLikeProjects(TableNode $table): void
  {
    $all_like_similarities = $this->getUserLikeSimilarityRelationRepository()->findAll();
    $all_like_similarities_count = count($all_like_similarities);
    $expected_like_similarities = $table->getHash();
    Assert::assertEquals(count($expected_like_similarities), $all_like_similarities_count,
      'Wrong number of returned similarity entries');
    for ($i = 0; $i < $all_like_similarities_count; ++$i) {
      /** @var UserLikeSimilarityRelation $like_similarity */
      $like_similarity = $all_like_similarities[$i];
      Assert::assertEquals(
        $expected_like_similarities[$i]['first_user_id'],
        $like_similarity->getFirstUserId(),
        'Wrong value for first_user_id or wrong order of results'
      );
      Assert::assertEquals(
        $expected_like_similarities[$i]['second_user_id'],
        $like_similarity->getSecondUserId(),
        'Wrong value for second_user_id'
      );
      Assert::assertEquals(
        round((float) $expected_like_similarities[$i]['similarity'], 3),
        round($like_similarity->getSimilarity(), 3),
        'Wrong value for similarity'
      );
    }
  }

  #[\Behat\Step\Then('/^I should get following remix similarities:$/')]
  public function iShouldGetFollowingRemixProjects(TableNode $table): void
  {
    $all_remix_similarities = $this->getUserRemixSimilarityRelationRepository()->findAll();
    $all_remix_similarities_count = count($all_remix_similarities);
    $expected_remix_similarities = $table->getHash();
    Assert::assertEquals(count($expected_remix_similarities), $all_remix_similarities_count,
      'Wrong number of returned similarity entries');
    for ($i = 0; $i < $all_remix_similarities_count; ++$i) {
      /** @var UserRemixSimilarityRelation $remix_similarity */
      $remix_similarity = $all_remix_similarities[$i];
      Assert::assertEquals(
        $expected_remix_similarities[$i]['first_user_id'], $remix_similarity->getFirstUserId(),
        'Wrong value for first_user_id or wrong order of results'
      );
      Assert::assertEquals(
        $expected_remix_similarities[$i]['second_user_id'], $remix_similarity->getSecondUserId(),
        'Wrong value for second_user_id'
      );
      Assert::assertEquals(round((float) $expected_remix_similarities[$i]['similarity'], 3),
        round($remix_similarity->getSimilarity(), 3),
        'Wrong value for similarity');
    }
  }

  #[\Behat\Step\Given('/^I have a project with arduino, mindstorms and phiro extensions$/')]
  public function iHaveAProjectWithArduinoMindstormsAndPhiroExtensions(): void
  {
    $filesystem = new Filesystem();
    $original_file = $this->FIXTURES_DIR.'extensions.catrobat';
    $target_file = sys_get_temp_dir().'/project_generated.catrobat';
    $filesystem->copy($original_file, $target_file, true);
  }

  /**
   * @throws \Exception
   */
  #[\Behat\Step\Then('/^We can\\\'t test anything here$/')]
  public function weCantTestAnythingHere(): never
  {
    throw new \Exception(':(');
  }

  #[\Behat\Step\Then('the button :button should be disabled until download is finished')]
  public function theButtonShouldBeDisabledUntilDownloadIsFinished(string $button): void
  {
    $this->theElementShouldBeVisible($button);
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the featured table:$/')]
  public function iShouldSeeTheFeaturedTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['Id']);
      $this->assertSession()->pageTextContains($user_stat['Project']);
      $this->assertSession()->pageTextContains($user_stat['Url']);
      $this->assertSession()->pageTextContains($user_stat['Flavor']);
      $this->assertSession()->pageTextContains($user_stat['Priority']);
    }
  }

  #[\Behat\Step\Given('/^I click on the "([^"]*)" link$/')]
  public function iClickOnTheLink(string $arg1): void
  {
    $page = $this->getSession()->getPage();
    $link = $page->findLink($arg1);
    $link->click();
  }

  #[\Behat\Step\Then('/^I write "([^"]*)" in textarea with label "([^"]*)"$/')]
  public function iWriteInTextareaWithLabel(string $arg1, string $arg2): void
  {
    $textarea = $this->getSession()->getPage()->findField($arg2);
    Assert::assertNotNull($textarea, 'Textarea not found');
    $textarea->setValue($arg1);
  }

  /**
   * @throws ElementNotFoundException
   */
  #[\Behat\Step\Then('/^I click on the button named "([^"]*)"/')]
  public function iClickOnTheButton(string $arg1): void
  {
    $this->assertSession()->elementExists('named', ['button', $arg1]);

    $this
      ->getSession()
      ->getPage()
      ->find('named', ['button', $arg1])
      ->click()
    ;
  }

  /**
   * @throws ResponseTextException
   */
  #[\Behat\Step\Then('/^I should see the user table:$/')]
  public function iShouldSeeTheUserTable(TableNode $table): void
  {
    $user_stats = $table->getHash();
    foreach ($user_stats as $user_stat) {
      $this->assertSession()->pageTextContains($user_stat['username']);
      $this->assertSession()->pageTextContains($user_stat['email']);
      $this->assertSession()->pageTextContains($user_stat['groups']);
      $this->assertSession()->pageTextContains($user_stat['enabled']);
      $this->assertSession()->pageTextContains($user_stat['createdAt']);
    }
  }

  // --------------------------------------------------------------------------------------------------------------------
  //  User Agent
  // --------------------------------------------------------------------------------------------------------------------

  protected function iUseTheUserAgent(string $user_agent): void
  {
    $this->getSession()->setRequestHeader('User-Agent', $user_agent);
  }

  protected function iUseTheUserAgentParameterized(string $lang_version, string $flavor, string $app_version, string $build_type, string $theme = Flavor::POCKETCODE): void
  {
    // see org.catrobat.catroid.ui.WebViewActivity
    $platform = 'Android';
    $user_agent = 'Catrobat/'.$lang_version.' '.$flavor.'/'.$app_version.' Platform/'.$platform.
      ' BuildType/'.$build_type.' Theme/'.$theme;
    $this->iUseTheUserAgent($user_agent);
  }

  protected function generateFileInPath(string $path, string $filename, string $size): void
  {
    $full_filename = $path.'/'.$filename;
    $dirname = dirname($full_filename);
    if (!is_dir($dirname)) {
      mkdir($dirname, 0755, true);
    }

    $file_path = fopen($full_filename, 'w'); // open in write mode.
    if (false !== $file_path) {
      fseek($file_path, (int) $size - 1, SEEK_CUR); // seek to SIZE-1
      fwrite($file_path, 'a'); // write a dummy char at SIZE position
      fclose($file_path); // close the file.
    }
  }

  /**
   * @throws \Exception
   */
  protected function iSelectTheOptionInThePopup(string $option): void
  {
    $page = $this->getSession()->getPage();
    // click the input on the popup to show yes or no option
    $page
      ->find('css', '.editable-input')
      ->click()
    ;

    // click yes or no option
    if ('yes' === $option) {
      $page
        ->find('css', 'select.form-control > option:nth-child(2)')
        ->click()
      ;
    } else {
      $page
        ->find('css', 'select.form-control > option:nth-child(1)')
        ->click()
      ;
    }

    // click button to confirm the selection
    $page
      ->find('css', 'button.btn-sm:nth-child(1)')
      ->click()
    ;
  }

  /**
   * @throws ExpectationException
   */
  #[\Behat\Step\When('I fill in the element :selector with :value')]
  public function iFillInTheElementWith(string $selector, string $value): void
  {
    $element = $this->getSession()->getPage()->find('css', $selector);
    if (null === $element) {
      throw new ExpectationException("Element '{$selector}' was not found", $this->getSession());
    }
    $element->setValue($value);
  }

  /**
   * @throws ExpectationException
   */
  #[\Behat\Step\Then('the element :selector should not contain :value')]
  public function theElementShouldNotContain(string $selector, string $value): void
  {
    $element = $this->getSession()->getPage()->find('css', $selector);
    if (null === $element) {
      throw new ExpectationException("Element '{$selector}' was not found", $this->getSession());
    }
    if (str_contains((string) $element->getText(), $value)) {
      throw new ExpectationException("Element '{$selector}' contains '{$value}' but should not", $this->getSession());
    }
  }
}
