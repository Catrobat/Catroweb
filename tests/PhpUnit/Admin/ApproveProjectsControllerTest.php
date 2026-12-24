  public function testNextRandomIdExcludesCurrentProject(): void
  {
    $query = $this->createMock(Query::class);
    $query->expects($this->once())
      ->method('getScalarResult')
      ->willReturn([['id' => 'proj-2']])
    ;

    $queryBuilder = $this->createMock(QueryBuilder::class);
    $queryBuilder->method('select')->willReturnSelf();
    $queryBuilder->method('from')->willReturnSelf();
    $queryBuilder->method('where')->willReturnSelf();

    $andWhereCalls = [];

    $queryBuilder->expects($this->exactly(2))
      ->method('andWhere')
      ->willReturnCallback(function (string $predicate) use ($queryBuilder, &$andWhereCalls) {
        $andWhereCalls[] = $predicate;

        return $queryBuilder;
      })
    ;

    $queryBuilder->expects($this->once())
      ->method('setParameter')
      ->with('exclude_id', 'proj-1')
      ->willReturnSelf()
    ;

    $queryBuilder->method('getQuery')->willReturn($query);

    $entityManager = $this->createStub(EntityManagerInterface::class);
    $entityManager->method('createQueryBuilder')->willReturn($queryBuilder);

    $controller = new ApproveProjectsController($entityManager);
    $method = new \ReflectionMethod(
      ApproveProjectsController::class,
      'getNextRandomApproveProjectId'
    );

    $this->assertSame('proj-2', $method->invoke($controller, 'proj-1'));

    $this->assertContains('p.id != :exclude_id', $andWhereCalls);
  }
  