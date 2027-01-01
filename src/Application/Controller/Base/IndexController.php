<?php

declare(strict_types=1);

namespace App\Application\Controller\Base;

use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Utility\UtilityApiLoader;
use App\Api\Services\Utility\UtilityResponseManager;
use App\Application\Locale\LocaleEventListener;
use App\DB\Entity\System\MaintenanceInformation;
use App\DB\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class IndexController extends AbstractController
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly TranslatorInterface $translator,
    private readonly UtilityApiLoader $utilityApiLoader,
    private readonly UtilityResponseManager $utilityResponseManager,
    private readonly RequestStack $requestStack,
    private readonly ParameterBagInterface $parameterBag,
    private readonly ?FollowersApiLoader $followersApiLoader = null,
  ) {
  }

  #[Route(path: '/', name: 'index', methods: ['GET'])]
  #[Route(path: '/exit', name: 'exit-webview', methods: ['GET'])]
  public function index(): Response
  {
    /** @var User|null $user */
    $user = $this->getUser();

    $first_banner = $this->getFirstBannerData();

    return $this->render('Index/IndexPage.html.twig', [
      'is_first_oauth_login' => null !== $user && $user->isOauthUser() && !$user->isOauthPasswordCreated(),
      'first_banner' => $first_banner,
      'has_following' => null !== $user && null !== $this->followersApiLoader && $this->followersApiLoader->countFollowing($user) > 0,
    ]);
  }

  private function getFirstBannerData(): ?array
  {
    try {
      $flavor = $this->getCurrentFlavor();
      $banners = $this->utilityApiLoader->getActiveBannersKeyset(1, flavor: $flavor, locale: $this->requestStack->getCurrentRequest()?->attributes->get(LocaleEventListener::VISITOR_LOCALE));
      if ([] === $banners) {
        return null;
      }

      $banner = $banners[0];
      $response = $this->utilityResponseManager->createFeaturedBannerResponse($banner);

      return [
        'link_url' => $response->getLinkUrl(),
        'title' => $response->getTitle() ?? '',
        'image_variants' => $this->utilityResponseManager->getFeaturedBannerVariants($banner),
      ];
    } catch (\Throwable) {
      return null;
    }
  }

  private function getCurrentFlavor(): string
  {
    /** @var string $defaultFlavor */
    $defaultFlavor = $this->parameterBag->get('defaultFlavor');

    return $this->requestStack->getCurrentRequest()?->attributes->get('flavor') ?? $defaultFlavor;
  }

  #[Route(path: '/maintenance/list', name: 'maintenance_list', methods: ['GET'])]
  public function getMaintenanceInformation(Request $request): JsonResponse
  {
    $maintenanceInformationRepository = $this->entityManager->getRepository(MaintenanceInformation::class);
    $maintenanceInformation = $maintenanceInformationRepository->findAll();
    $result = [];
    foreach ($maintenanceInformation as $info) {
      if ($info->isActive() && !$request->getSession()->has((string) $info->getId())) {
        $hasDates = null !== $info->getLtmMaintenanceStart() && null !== $info->getLtmMaintenanceEnd();
        $translationKey = $hasDates
          ? 'maintenanceinformations.maintenance_information.feature_1'
          : 'maintenanceinformations.maintenance_information.feature_2';
        $additionalInfo = $info->getLtmAdditionalInformation();

        $result[] = [
          'id' => $info->getId(),
          'icon' => $info->getIcon(),
          'message' => $this->translator->trans($translationKey, [], 'catroweb'),
          'feature_name' => $info->getInternalTitle(),
          'maintenance_start' => $info->getLtmMaintenanceStart()?->format('Y-m-d'),
          'maintenance_end' => $info->getLtmMaintenanceEnd()?->format('Y-m-d'),
          'additional_info' => null === $additionalInfo || '' === $additionalInfo ? null : $this->translator->trans('maintenanceinformations.maintenance_information.additional_info', ['additionalInfo' => $additionalInfo], 'catroweb'),
        ];
      }
    }

    return new JsonResponse($result);
  }

  #[Route(path: '/maintenance/close/{viewId}', name: 'close_maintenance_view', methods: ['POST'])]
  public function closeMaintenanceView(Request $request, string $viewId): JsonResponse
  {
    // The id is used as a session key: anything but a banner id would overwrite other session data.
    if (!ctype_digit($viewId)) {
      return new JsonResponse(['success' => false], Response::HTTP_NOT_FOUND);
    }

    try {
      $request->getSession()->set($viewId, true);

      return new JsonResponse(['success' => true]);
    } catch (\Exception $exception) {
      return new JsonResponse(['success' => false, 'error' => $exception->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
    }
  }
}
