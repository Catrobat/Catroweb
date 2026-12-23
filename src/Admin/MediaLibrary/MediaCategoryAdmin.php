<?php

declare(strict_types=1);

namespace App\Admin\MediaLibrary;

use App\DB\Entity\MediaLibrary\MediaCategory;
use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use Sonata\AdminBundle\Admin\AbstractAdmin;
use Sonata\AdminBundle\Datagrid\DatagridInterface;
use Sonata\AdminBundle\Datagrid\DatagridMapper;
use Sonata\AdminBundle\Datagrid\ListMapper;
use Sonata\AdminBundle\Exception\LockException;
use Sonata\AdminBundle\Form\FormMapper;
use Sonata\AdminBundle\Route\RouteCollectionInterface;
use Sonata\AdminBundle\Show\ShowMapper;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @phpstan-extends AbstractAdmin<MediaCategory>
 */
class MediaCategoryAdmin extends AbstractAdmin
{
  private MediaAssetRepository $asset_repository;

  #[Required]
  public function setAssetRepository(MediaAssetRepository $asset_repository): void
  {
    $this->asset_repository = $asset_repository;
  }

  /**
   * As the API (409): a category with files, active or not, is not deleted, because the database would delete the
   * files' rows with it and leave their files on disk.
   *
   * @throws LockException
   */
  #[\Override]
  protected function preRemove(object $object): void
  {
    if ($this->asset_repository->count(['category' => $object]) > 0) {
      $session = $this->hasRequest() ? $this->getRequest()->getSession() : null;
      if ($session instanceof FlashBagAwareSessionInterface) {
        $session->getFlashBag()->add('sonata_flash_error', sprintf('The category "%s" still has files. Move or delete them first.', $object));
      }

      throw new LockException('The media category still has files.');
    }
  }

  #[\Override]
  protected function generateBaseRouteName(bool $isChildAdmin = false): string
  {
    return 'admin_media_library_category';
  }

  #[\Override]
  protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
  {
    return 'media-library/category';
  }

  #[\Override]
  protected function configureDefaultSortValues(array &$sortValues): void
  {
    $sortValues[DatagridInterface::SORT_BY] = 'priority';
    $sortValues[DatagridInterface::SORT_ORDER] = 'ASC';
  }

  #[\Override]
  protected function configureFormFields(FormMapper $form): void
  {
    $form
      ->add('name', TextType::class)
      ->add('description', TextareaType::class, ['required' => false])
      ->add('priority', IntegerType::class)
    ;
  }

  #[\Override]
  protected function configureDatagridFilters(DatagridMapper $filter): void
  {
    $filter
      ->add('name')
      ->add('priority')
    ;
  }

  #[\Override]
  protected function configureListFields(ListMapper $list): void
  {
    $list
      ->addIdentifier('name')
      ->add('description')
      ->add('priority')
      ->add('created_at')
      ->add('updated_at')
      ->add(ListMapper::NAME_ACTIONS, null, ['actions' => ['edit' => [], 'delete' => []]])
    ;
  }

  #[\Override]
  protected function configureShowFields(ShowMapper $show): void
  {
    $show
      ->add('name')
      ->add('description')
      ->add('priority')
      ->add('created_at')
      ->add('updated_at')
    ;
  }

  #[\Override]
  protected function configureRoutes(RouteCollectionInterface $collection): void
  {
    $collection->clearExcept(['list', 'create', 'edit', 'delete', 'show']);
  }
}
