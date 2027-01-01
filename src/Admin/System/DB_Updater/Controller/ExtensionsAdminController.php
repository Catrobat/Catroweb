<?php

declare(strict_types=1);

namespace App\Admin\System\DB_Updater\Controller;

use App\DB\Entity\Project\Extension;
use App\System\Commands\Helpers\CommandHelper;
use Sonata\AdminBundle\Controller\CRUDController;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @phpstan-extends CRUDController<Extension>
 */
class ExtensionsAdminController extends CRUDController
{
  public function __construct(
    protected KernelInterface $kernel,
  ) {
  }

  #[\Override]
  public function listAction(Request $request): Response
  {
    $this->admin->checkAccess('list');

    return $this->render('Admin/SystemManagement/DbUpdater/Extensions.html.twig', [
      'action' => 'update_extensions',
      'updateExtensionsUrl' => $this->admin->generateUrl('update_extensions'),
    ]);
  }

  /**
   * @throws \Exception
   */
  public function updateExtensionsAction(Request $request): RedirectResponse
  {
    if (!$this->admin->isGranted('TAGS')) {
      throw new AccessDeniedException();
    }

    $this->validateCsrfToken($request, 'admin_action');

    $output = new BufferedOutput();
    $result = CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:update:extensions'], ['timeout' => 86400], '', $output, $this->kernel
    );

    if (0 === $result) {
      $this->addFlash('sonata_flash_success', 'Extensions have been successfully updated');
    } else {
      $this->addFlash('sonata_flash_error', "Updating extensions failed!\n".$this->escapeHtml($output->fetch()));
    }

    return new RedirectResponse($this->admin->generateUrl('list'));
  }
}
