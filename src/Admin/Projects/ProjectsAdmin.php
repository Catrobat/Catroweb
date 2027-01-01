<?php

declare(strict_types=1);

namespace App\Admin\Projects;

use App\Admin\AutocompleteAccessTrait;
use App\Admin\Users\UserAdmin;
use App\DB\Entity\Project\Project;
use App\Storage\ScreenshotRepository;
use App\Storage\StorageLifecycleService;
use Sonata\AdminBundle\Admin\AbstractAdmin;
use Sonata\AdminBundle\Datagrid\DatagridInterface;
use Sonata\AdminBundle\Datagrid\DatagridMapper;
use Sonata\AdminBundle\Datagrid\ListMapper;
use Sonata\AdminBundle\Form\FormMapper;
use Sonata\AdminBundle\Form\Type\ModelAutocompleteType;
use Sonata\AdminBundle\Object\Metadata;
use Sonata\AdminBundle\Object\MetadataInterface;
use Sonata\AdminBundle\Route\RouteCollectionInterface;
use Sonata\AdminBundle\Show\ShowMapper;
use Sonata\DoctrineORMAdminBundle\Filter\DateTimeRangeFilter;
use Sonata\DoctrineORMAdminBundle\Filter\NumberFilter;
use Sonata\Form\Type\DateTimeRangePickerType;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * @phpstan-extends AbstractAdmin<Project>
 */
class ProjectsAdmin extends AbstractAdmin
{
  use AutocompleteAccessTrait;
  use ProjectPreUpdateTrait;

  #[\Override]
  protected function generateBaseRouteName(bool $isChildAdmin = false): string
  {
    return 'admin_projects';
  }

  #[\Override]
  protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
  {
    return 'project';
  }

  protected const int SAFE_FOR_KIDS = 0;

  protected const int NOT_FOR_KIDS_MOD = 2;

  #[\Override]
  protected function configureDefaultSortValues(array &$sortValues): void
  {
    $sortValues[DatagridInterface::SORT_BY] = 'uploaded_at';
    $sortValues[DatagridInterface::SORT_ORDER] = 'DESC';
  }

  public function __construct(
    private readonly ScreenshotRepository $screenshot_repository,
    protected TokenStorageInterface $security_token_storage,
    private readonly ParameterBagInterface $parameter_bag,
    private readonly StorageLifecycleService $storage_lifecycle,
  ) {
  }

  #[\Override]
  public function getObjectMetadata($object): MetadataInterface
  {
    return new Metadata($object->getName(), $object->getDescription(), $this->getThumbnailImageUrl($object));
  }

  public function getThumbnailImageUrl(mixed $object): string
  {
    return '/'.$this->screenshot_repository->getThumbnailWebPath($object->getId());
  }

  /**
   * {@inheritdoc}
   *
   * Fields to be shown on create/edit forms
   */
  #[\Override]
  protected function configureFormFields(FormMapper $form): void
  {
    $form
      ->add('name', TextType::class, ['label' => 'Program name'])
      ->add('description')
      ->add('user', ModelAutocompleteType::class, [
        'property' => 'username',
        'target_admin_access_action' => UserAdmin::AUTOCOMPLETE,
        'btn_add' => false,
        'strict' => true,
      ])
      ->add('flavor')
      ->add('visible', null, ['required' => false])
      ->add('approved', null, ['required' => false])
      ->add('storage_protected', null, ['required' => false, 'label' => 'Storage Protected'])
    ;
  }

  /**
   * {@inheritdoc}
   *
   * Fields to be shown on filter forms
   */
  #[\Override]
  protected function configureDatagridFilters(DatagridMapper $filter): void
  {
    $filter
      ->add('id')
      ->add('name')
      ->add('user.username', null, ['label' => 'Username'])
      ->add('uploaded_at', DateTimeRangeFilter::class, ['field_type' => DateTimeRangePickerType::class,
        'label' => 'Upload Time', ])
      ->add('flavor')
      ->add('approved', null, ['label' => 'Whitelisted'])
      ->add('visible')
      ->add('private')
      ->add('storage_protected', null, ['label' => 'Protected'])
      ->add('not_for_kids', NumberFilter::class, [
        'field_type' => ChoiceType::class,
        'field_options' => [
          'choices' => [
            'Safe for kids' => self::SAFE_FOR_KIDS,
            'Not for kids' => self::NOT_FOR_KIDS_MOD,
          ],
        ],
      ])
      ->add('debug_build', null, ['label' => 'Debug Build'])
    ;
  }

  /**
   * {@inheritdoc}
   *
   * Fields to be shown on lists
   */
  #[\Override]
  protected function configureListFields(ListMapper $list): void
  {
    $flavor_options = $this->parameter_bag->get('flavors');

    $choices = [];
    if (is_array($flavor_options)) {
      foreach ($flavor_options as $flavor) {
        $choices[$flavor] = $flavor;
      }
    }

    $list
      ->add('id', 'string', [
        'label' => 'UUID',
        'sortable' => false,
        'template' => 'Admin/Projects/UuidLink.html.twig',
      ])
      ->add('uploaded_at', null, ['label' => 'Upload Time'])
      ->addIdentifier('name', 'string', ['sortable' => false])
      ->add('user')
      ->add('flavor', 'choice', [
        'editable' => true,
        'sortable' => false,
        'choices' => $choices,
      ])
      ->add('views')
      ->add('downloads')
      ->add('filesize', 'string', [
        'label' => 'Size',
        'sortable' => false,
        'template' => 'Admin/Projects/FilesizeField.html.twig',
      ])
      ->add('thumbnail', 'string', [
        'accessor' => $this->getThumbnailImageUrl(...),
        'template' => 'Admin/Projects/ThumbnailImageList.html.twig',
      ])
      ->add('private', null, ['editable' => true, 'sortable' => false])
      ->add('approved', null, ['editable' => true, 'sortable' => false, 'label' => 'Whitelisted'])
      ->add('visible', null, ['editable' => true, 'sortable' => false])
      ->add('storage_protected', null, ['editable' => true, 'sortable' => false, 'label' => 'Protected'])
      ->add('debug_build', null, ['editable' => false, 'sortable' => false, 'label' => 'Debug'])
      ->add('not_for_kids', 'choice', [
        'editable' => true,
        'sortable' => false,
        'choices' => [
          self::SAFE_FOR_KIDS => 'Safe for kids',
          self::NOT_FOR_KIDS_MOD => 'Not for kids',
        ],
      ])
      ->add('retention', 'string', [
        'label' => 'Retention',
        'sortable' => false,
        'accessor' => $this->storage_lifecycle->getRetentionInfo(...),
        'template' => 'Admin/Projects/RetentionField.html.twig',
      ])
      ->add(ListMapper::NAME_ACTIONS, null, ['actions' => [
        'actions' => ['template' => 'Admin/CRUD/list__action_project_actions.html.twig'],
      ]])
    ;
  }

  #[\Override]
  protected function configureShowFields(ShowMapper $show): void
  {
    $flavor_options = $this->parameter_bag->get('flavors');

    $choices = [];
    if (is_array($flavor_options)) {
      foreach ($flavor_options as $flavor) {
        $choices[$flavor] = $flavor;
      }
    }

    $show
      ->add('uploaded_at', null, ['label' => 'Upload Time'])
      ->add('user')
      ->add('flavor', 'choice', [
        'editable' => true,
        'sortable' => false,
        'choices' => $choices,
      ])
      ->add('views')
      ->add('downloads')
      ->add('thumbnail', 'string',
        [
          'accessor' => $this->getThumbnailImageUrl(...),
          'template' => 'Admin/Projects/ThumbnailImageList.html.twig',
        ]
      )
      ->add('private', null, ['editable' => false, 'sortable' => false])
      ->add('approved', null, ['editable' => true, 'sortable' => false])
      ->add('visible', null, ['editable' => true, 'sortable' => false])
    ;
  }

  #[\Override]
  protected function configureRoutes(RouteCollectionInterface $collection): void
  {
    $collection
      ->remove('create')
      ->remove('delete')
      ->remove('export')
      ->add('hardDelete', $this->getRouterIdParameter().'/hard-delete', methods: ['POST'])
      ->add('softDelete', $this->getRouterIdParameter().'/soft-delete', methods: ['POST'])
      ->add('toggleProtected', $this->getRouterIdParameter().'/toggle-protected', methods: ['POST'])
      ->add('toggleApproved', $this->getRouterIdParameter().'/toggle-approved', methods: ['POST'])
    ;
  }
}
