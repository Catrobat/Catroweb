@homepage
Feature: Project list to provides users with different categories of projects

  Background:
    Given there are projects:
      | id               | name           |
      | the-only-project | TheOnlyProject |

  Scenario Outline: Each project list has a unique category title
    Given I am on <page>
    And I wait for the page to be loaded
    Then the element <category> should be visible
    Then the <category> element should contain <title>
    Examples:
      | category                                            | title               | page |
      | "#home-projects__trending .project-list__title"     | "Trending projects" | "/"  |
      | "#home-projects__popular .project-list__title"      | "Popular projects"  | "/"  |

  Scenario Outline: Each project list has its own show more button
    Given I am on <page>
    And I wait for the page to be loaded
    Then the element <category> should be visible
    Examples:
      | category                                                              | page |
      | "#home-projects__trending .project-list__title__btn-toggle__icon"     | "/"  |
      | "#home-projects__popular .project-list__title__btn-toggle__icon"      | "/"  |

  Scenario Outline: The show more control of a project list is a button
    Given I am on <page>
    And I wait for the page to be loaded
    Then the element <button> should be visible
    Examples:
      | button                                                            | page |
      | "#home-projects__trending button.project-list__title__btn-toggle" | "/"  |
      | "#home-projects__popular button.project-list__title__btn-toggle"  | "/"  |

  Scenario Outline: Each project list has its own container
    Given I am on <page>
    And I wait for the page to be loaded
    Then the element <category> should be visible
    Examples:
      | category                                           | page |
      | "#home-projects__trending .projects-container"     | "/"  |
      | "#home-projects__popular .projects-container"      | "/"  |

  Scenario: A project container is filled with projects
    Given I am on homepage
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".projects-container .project-list__project" should be visible

  Scenario: A project should have a name
    Given I am on homepage
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".project-list__project .project-list__project__name" should be visible
    And the ".project-list__project .project-list__project__name" element should contain "TheOnlyProject"

  Scenario: A project should have an image
    Given I am on homepage
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".project-list__project img" should be visible

  Scenario Outline: A project list project has a unique property
    Given I am on <page>
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element <category> should be visible
    And the <category> element should contain <value>
    Examples:
      | category                                                                  | value    | page |
      | "#home-projects__popular .project-list__project__property-author"         | "person" | "/"  |
      | "#home-projects__trending .project-list__project__property-author"        | "person" | "/"  |

  Scenario Outline: A click on a project redirects to the project page
    Given I am on <page>
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click <project>
    And I wait for the page to be loaded
    Then I should be on "/app/project/the-only-project"
    Examples:
      | project                                              | page |
      | "#home-projects__trending .project-list__project"    | "/"  |

  Scenario Outline: The show more button opens a full page only with projects from the category
    Given I am on homepage
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element <category> should be visible
    When I click <category>
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should be on <page>
    And the "#top-app-bar__title" element should contain <title>
    And the ".project-list__project .project-list__project__name" element should contain "TheOnlyProject"
    When I click "#top-app-bar__title"
    And I wait for the page to be loaded
    Then I should be on <page>
    When I click "#top-app-bar__back__btn-back"
    And I wait for the page to be loaded
    Then I should be on "/app/"
    And the "#top-app-bar__title" element should contain "Catrobat community"
    Examples:
      | category                                                              | title               | page                            |
      | "#home-projects__trending .project-list__title__btn-toggle__icon"     | "Trending projects" | "/app/#home-projects__trending" |
      | "#home-projects__popular .project-list__title__btn-toggle__icon"      | "Popular projects"  | "/app/#home-projects__popular"  |

  Scenario: Going back from a project opened in the full view shows the full view again
    Given I am on homepage
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#home-projects__trending .project-list__title__btn-toggle__icon"
    And I wait for AJAX to finish
    And I click "#home-projects__trending .project-list__project"
    And I wait for the page to be loaded
    Then I should be on "/app/project/the-only-project"
    When I move backward one page
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should be on "/app/#home-projects__trending"
    And the "#top-app-bar__title" element should contain "Trending projects"
    When I click "#top-app-bar__back__btn-back"
    And I wait for the page to be loaded
    Then the "#top-app-bar__title" element should contain "Catrobat community"
