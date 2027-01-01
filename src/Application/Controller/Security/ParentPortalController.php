<?php

declare(strict_types=1);

namespace App\Application\Controller\Security;

use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\UserRepository;
use App\Security\Captcha\CaptchaVerifier;
use App\Security\ParentalConsent\ParentalConsentService;
use App\User\UserDataExporter;
use App\Utils\RateLimitKey;
use OpenAPI\Server\Service\SerializerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface as RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

class ParentPortalController extends AbstractController
{
  /**
   * The e-mail address a parent proved with the signed link and when the link expires, kept in the session by manage().
   * The CSRF tokens only prove that a request comes from our form, so each action checks this against the child.
   */
  private const string VERIFIED_PARENT_SESSION_KEY = 'parent_portal_verified';

  public function __construct(
    private readonly ParentalConsentService $consent_service,
    private readonly VerifyEmailHelperInterface $verify_email_helper,
    private readonly UserRepository $user_repository,
    private readonly CaptchaVerifier $captcha_verifier,
    private readonly LoggerInterface $logger,
    private readonly RateLimiterFactory $parentPortalDailyLimiter,
    private readonly RateLimiterFactory $parentPortalIpDailyLimiter,
    private readonly UserDataExporter $data_exporter,
    private readonly SerializerInterface $serializer,
    private readonly TranslatorInterface $translator,
  ) {
  }

  #[Route(path: '/parent-info', name: 'parent_info', methods: ['GET'])]
  public function info(): Response
  {
    return $this->render('Security/ParentPortal/InfoPage.html.twig');
  }

  #[Route(path: '/parent', name: 'parent_portal', methods: ['GET'])]
  public function portal(): Response
  {
    return $this->render('Security/ParentPortal/PortalPage.html.twig');
  }

  #[Route(path: '/parent/send-link', name: 'parent_send_link', methods: ['POST'])]
  public function sendLink(Request $request): Response
  {
    $data = json_decode($request->getContent(), true) ?? [];
    $email = trim((string) ($data['email'] ?? ''));

    if ('' === $email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      return $this->json(['email' => $this->translator->trans('parent.flash.invalidEmail', [], 'catroweb')], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    $ip = $request->getClientIp() ?? 'unknown';

    $captchaResult = $this->captcha_verifier->verify($data['captcha_token'] ?? '', $ip);
    if (!$captchaResult['success']) {
      return new Response(null, Response::HTTP_FORBIDDEN);
    }

    $ipKey = RateLimitKey::forIp($ip);
    if (!$this->parentPortalIpDailyLimiter->create($ipKey)->consume()->isAccepted()) {
      return new Response(null, Response::HTTP_TOO_MANY_REQUESTS);
    }

    $limiter = $this->parentPortalDailyLimiter->create($ipKey.'_'.hash('sha256', mb_strtolower($email)));
    if (!$limiter->consume()->isAccepted()) {
      return new Response(null, Response::HTTP_TOO_MANY_REQUESTS);
    }

    // Always return success to avoid email enumeration
    $this->consent_service->sendManagementLink($email);

    return new Response(null, Response::HTTP_NO_CONTENT);
  }

  #[Route(path: '/parent/manage', name: 'parent_management', methods: ['GET'])]
  public function manage(Request $request): Response
  {
    try {
      $this->verify_email_helper->validateEmailConfirmationFromRequest($request,
        'parent',
        $request->query->get('email', '')
      );
    } catch (VerifyEmailExceptionInterface $e) {
      $this->logger->warning('Parent management link verification failed: '.$e->getReason());
      $this->addFlash('error', $this->translator->trans('parent.flash.invalidLink', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $parent_email = $request->query->getString('email');
    $request->getSession()->set(self::VERIFIED_PARENT_SESSION_KEY, [
      'email' => $parent_email,
      // Signed with the link, so the access never outlives the link itself.
      'expires_at' => $request->query->getInt('expires'),
    ]);
    $children = $this->consent_service->getChildrenByParentEmail($parent_email);

    if ([] === $children) {
      $this->addFlash('error', $this->translator->trans('parent.flash.noAccounts', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    return $this->render('Security/ParentPortal/ManagePage.html.twig', [
      'children' => $children,
      'parent_email' => $parent_email,
    ]);
  }

  #[Route(path: '/parent/revoke/{id}', name: 'parent_revoke_consent', methods: ['POST'])]
  public function revokeConsent(Request $request, string $id): Response
  {
    if (!$this->isCsrfTokenValid('parent_revoke_'.$id, $request->request->getString('_csrf_token'))) {
      $this->addFlash('error', $this->translator->trans('parent.flash.invalidRequest', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $user = $this->user_repository->find($id);
    if (!$user instanceof User) {
      $this->addFlash('error', $this->translator->trans('parent.flash.accountNotFound', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    if (!$this->isVerifiedParentOf($request, $user)) {
      $this->addFlash('error', $this->translator->trans('parent.flash.sessionExpired', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $parentEmail = $user->getParentEmail() ?? '';
    $this->consent_service->revokeConsent($user, $request->getClientIp());
    $children = $this->consent_service->getChildrenByParentEmail($parentEmail);
    $this->addFlash('success', $this->translator->trans('parent.flash.consentRevoked', ['%username%' => $user->getUsername()], 'catroweb'));

    return $this->render('Security/ParentPortal/ManagePage.html.twig', [
      'children' => $children,
      'parent_email' => $parentEmail,
    ]);
  }

  #[Route(path: '/parent/grant/{id}', name: 'parent_grant_consent', methods: ['POST'])]
  public function grantConsent(Request $request, string $id): Response
  {
    if (!$this->isCsrfTokenValid('parent_grant_'.$id, $request->request->getString('_csrf_token'))) {
      $this->addFlash('error', $this->translator->trans('parent.flash.invalidRequest', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $user = $this->user_repository->find($id);
    if (!$user instanceof User) {
      $this->addFlash('error', $this->translator->trans('parent.flash.accountNotFound', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    if (!$this->isVerifiedParentOf($request, $user)) {
      $this->addFlash('error', $this->translator->trans('parent.flash.sessionExpired', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $parentEmail = $user->getParentEmail() ?? '';
    $this->consent_service->confirmConsent($user, $request->getClientIp());
    $children = $this->consent_service->getChildrenByParentEmail($parentEmail);
    $this->addFlash('success', $this->translator->trans('parent.flash.consentGranted', ['%username%' => $user->getUsername()], 'catroweb'));

    return $this->render('Security/ParentPortal/ManagePage.html.twig', [
      'children' => $children,
      'parent_email' => $parentEmail,
    ]);
  }

  #[Route(path: '/parent/delete/{id}', name: 'parent_delete_account', methods: ['POST'])]
  public function deleteAccount(Request $request, string $id): Response
  {
    if (!$this->isCsrfTokenValid('parent_delete_'.$id, $request->request->getString('_csrf_token'))) {
      $this->addFlash('error', $this->translator->trans('parent.flash.invalidRequest', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $user = $this->user_repository->find($id);
    if (!$user instanceof User) {
      $this->addFlash('error', $this->translator->trans('parent.flash.accountNotFound', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    if (!$this->isVerifiedParentOf($request, $user)) {
      $this->addFlash('error', $this->translator->trans('parent.flash.sessionExpired', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $username = $user->getUsername();
    $parentEmail = $user->getParentEmail() ?? '';
    $this->consent_service->deleteChildAccount($user, $request->getClientIp());
    $children = $this->consent_service->getChildrenByParentEmail($parentEmail);
    $this->addFlash('success', $this->translator->trans('parent.flash.accountDeleted', ['%username%' => $username], 'catroweb'));

    return $this->render('Security/ParentPortal/ManagePage.html.twig', [
      'children' => $children,
      'parent_email' => $parentEmail,
    ]);
  }

  #[Route(path: '/parent/export/{id}', name: 'parent_request_export', methods: ['POST'])]
  public function requestExport(Request $request, string $id): Response
  {
    if (!$this->isCsrfTokenValid('parent_export_'.$id, $request->request->getString('_csrf_token'))) {
      $this->addFlash('error', $this->translator->trans('parent.flash.invalidRequest', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $user = $this->user_repository->find($id);
    if (!$user instanceof User) {
      $this->addFlash('error', $this->translator->trans('parent.flash.accountNotFound', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    if (!$this->isVerifiedParentOf($request, $user)) {
      $this->addFlash('error', $this->translator->trans('parent.flash.sessionExpired', [], 'catroweb'));

      return $this->redirectToRoute('parent_portal');
    }

    $this->consent_service->logAction($user, 'data_export_requested', $user->getParentEmail() ?? '', $request->getClientIp());

    // The same data the child can download, so the two exports cannot drift apart.
    /** @var array{profile: array<string, mixed>, reports: list<mixed>} $export */
    $export = json_decode(
      $this->serializer->serialize($this->data_exporter->export($user), 'application/json'),
      true,
      flags: JSON_THROW_ON_ERROR,
    );
    $export['profile']['is_minor'] = $user->isMinor();
    // A child may have written something confidential in a report, so only the child gets the reports.
    unset($export['reports']);

    $response = new JsonResponse($export, Response::HTTP_OK, [
      'Content-Disposition' => HeaderUtils::makeDisposition(
        HeaderUtils::DISPOSITION_ATTACHMENT,
        'catrobat-data-export.json',
        'catrobat-data-export-'.self::asciiFilename((string) $user->getUsername()).'.json'
      ),
    ]);
    $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    return $response;
  }

  /**
   * The verified e-mail address must still be the one of the child: a parent address changed after the link was
   * opened (consent-pending "change parent email") ends the right to act.
   */
  private function isVerifiedParentOf(Request $request, User $user): bool
  {
    $verified = $request->getSession()->get(self::VERIFIED_PARENT_SESSION_KEY);
    if (!is_array($verified) || !is_string($verified['email'] ?? null) || !is_int($verified['expires_at'] ?? null)) {
      return false;
    }

    if (time() >= $verified['expires_at']) {
      return false;
    }

    $parent_email = $user->getParentEmail() ?? '';

    return '' !== $parent_email && mb_strtolower($verified['email']) === mb_strtolower($parent_email);
  }

  /**
   * Only [A-Za-z0-9_-] survive, so the result is safe inside a header.
   *
   * @psalm-taint-escape header
   * @psalm-taint-escape html
   */
  private static function asciiFilename(string $name): string
  {
    return (string) preg_replace('/[^A-Za-z0-9_-]/', '_', $name);
  }
}
