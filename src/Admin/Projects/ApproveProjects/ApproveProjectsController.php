<?php

declare(strict_types=1);

namespace App\Admin\Projects\ApproveProjects;

use App\DB\Entity\Project\Project;
use Sonata\AdminBundle\Controller\CRUDController;
use Sonata\AdminBundle\Exception\LockException;
use Sonata\AdminBundle\Exception\ModelManagerThrowable;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * @phpstan-extends CRUDController<Project>
 */
class ApproveProjectsController extends CRUDController
{
  /**
   * @throws LockException
   * @throws ModelManagerThrowable
   */
  public function approveAction(Request $request): RedirectResponse
  {
    $this->admin->checkAccess('edit');
    $this->validateCsrfToken($request, 'admin_action');

    /** @var Project|null $object */
    $object = $this->admin->getSubject();
    if (null === $object) {
      return new RedirectResponse($this->admin->generateUrl('list'));
    }

    if ($object->getAutoHidden()) {
      return $this->redirectHeldProject();
    }

    $object->setApproved(true);
    $object->setVisible(true);

    $this->admin->update($object);
    $this->addFlash('sonata_flash_success', $this->escapeHtml($object->getName()).' approved. '.$this->getRemainingProjectCount().' remaining.');

    return new RedirectResponse($this->getRedirectionUrl());
  }

  public function skipAction(): RedirectResponse
  {
    $this->admin->checkAccess('edit');

    $object = $this->admin->getSubject();
    $this->addFlash('sonata_flash_warning', $this->escapeHtml($object->getName()).' skipped');

    return new RedirectResponse($this->getRedirectionUrl());
  }

  /**
   * @throws LockException
   * @throws ModelManagerThrowable
   */
  public function invisibleAction(Request $request): RedirectResponse
  {
    $this->admin->checkAccess('edit');
    $this->validateCsrfToken($request, 'admin_action');

    /** @var Project $project */
    $project = $this->admin->getSubject();
    if ($project->getAutoHidden()) {
      return $this->redirectHeldProject();
    }

    $project->setApproved(true);
    $project->setVisible(false);

    $this->admin->update($project);

    $this->addFlash('sonata_flash_success', $this->escapeHtml($project->getName()).' set to invisible'.$this->getRemainingProjectCount().' remaining.');

    return new RedirectResponse($this->getRedirectionUrl());
  }

  private function redirectHeldProject(): RedirectResponse
  {
    $this->addFlash('sonata_flash_error', 'This project is hidden by moderation and cannot be approved here.');

    return new RedirectResponse($this->admin->generateUrl('list'));
  }

  private function getRedirectionUrl(): string
  {
    $nextId = $this->getNextRandomApproveProjectId();
    if (null === $nextId) {
      return $this->admin->generateUrl('list');
    }

    return $this->admin->generateUrl('show', ['id' => $nextId]);
  }

  private function getNextRandomApproveProjectId(): ?string
  {
    $data_grid = $this->admin->getDatagrid();
    $objects = $data_grid->getResults();
    $objectsArray = $this->getObjectsArrayByObjects($objects);

    if ([] === $objectsArray) {
      return null;
    }

    $object_key = array_rand($objectsArray);
    $object = $objectsArray[$object_key];

    if (!$object instanceof Project) {
      return null;
    }

    return $object->getId();
  }

  private function getRemainingProjectCount(): int
  {
    $datagrid = $this->admin->getDatagrid();
    $objects = $datagrid->getResults();
    $objectsArray = $this->getObjectsArrayByObjects($objects);

    return count($objectsArray);
  }

  /**
   * @param iterable<mixed> $objects
   *
   * @return list<mixed>
   */
  private function getObjectsArrayByObjects(iterable $objects): array
  {
    $objectsArray = [];
    foreach ($objects as $object) {
      $objectsArray[] = $object;
    }

    return $objectsArray;
  }
}
