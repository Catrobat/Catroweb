<?php

declare(strict_types=1);

namespace App\Admin\Projects\ApproveProjects;

use App\DB\Entity\Project\Project;
use Doctrine\ORM\EntityManagerInterface;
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
  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
  ) {
  }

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

    $this->addFlash(
      'sonata_flash_success',
      $this->escapeHtml($object->getName()).' approved. '.$this->getRemainingProjectCount().' remaining.'
    );

    return new RedirectResponse($this->getRedirectionUrl($object->getId()));
  }

  public function skipAction(): RedirectResponse
  {
    $this->admin->checkAccess('edit');

    /** @var Project $object */
    $object = $this->admin->getSubject();

    $this->addFlash(
      'sonata_flash_warning',
      $this->escapeHtml($object->getName()).' skipped'
    );

    return new RedirectResponse($this->getRedirectionUrl($object->getId()));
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

    $this->addFlash(
      'sonata_flash_success',
      $this->escapeHtml($project->getName()).' set to invisible. '.$this->getRemainingProjectCount().' remaining.'
    );

    return new RedirectResponse($this->getRedirectionUrl($project->getId()));
  }

  private function redirectHeldProject(): RedirectResponse
  {
    $this->addFlash(
      'sonata_flash_error',
      'This project is hidden by moderation and cannot be approved here.'
    );

    return new RedirectResponse($this->admin->generateUrl('list'));
  }

  private function getRedirectionUrl(?string $excludeId = null): string
  {
    $nextId = $this->getNextRandomApproveProjectId($excludeId);

    if (null === $nextId) {
      return $this->admin->generateUrl('list');
    }

    return $this->admin->generateUrl('show', ['id' => $nextId]);
  }

  private function getNextRandomApproveProjectId(?string $excludeId = null): ?string
  {
    $qb = $this->entity_manager->createQueryBuilder()
      ->select('p.id')
      ->from(Project::class, 'p')
      ->where('p.approved = false')
      ->andWhere('p.auto_hidden = false')
    ;

    if (null !== $excludeId && '' !== $excludeId) {
      $qb->andWhere('p.id != :exclude_id')
        ->setParameter('exclude_id', $excludeId)
      ;
    }

    /** @var list<array{id: string}> $rows */
    $rows = $qb->getQuery()->getScalarResult();

    if ([] === $rows) {
      return null;
    }

    return (string) $rows[array_rand($rows)]['id'];
  }

  private function getRemainingProjectCount(): int
  {
    return (int) $this->entity_manager
      ->createQuery(
        'SELECT COUNT(p.id) FROM App\DB\Entity\Project\Project p WHERE p.approved = false AND p.auto_hidden = false'
      )
      ->getSingleScalarResult()
    ;
  }
}
