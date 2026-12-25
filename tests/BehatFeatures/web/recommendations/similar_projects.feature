@web @recommendations
Feature: There should be a similar projects carousel on project pages

  Background:
    Given there are users:
      | id | name     | password |
      | 1  | Catrobat | 123456   |
      | 2  | User1    | 123456   |
      | 3  | User2    | 123456   |
      | 4  | User3    | 123456   |
    And there are tags:
      | internal_title |
      | games          |
      | isolated       |
    And there are extensions:
      | internal_title |
      | arduino        |
    And there are projects:
      | id | name                | owned by | tags     | extensions | downloads | private |
      | 1  | Source Game         | Catrobat | games    | arduino    | 10        | false   |
      | 2  | Same Author Project | Catrobat | games    | arduino    | 99        | false   |
      | 3  | Arduino Match       | User1    |          | arduino    | 5         | false   |
      | 4  | Games Match         | User2    | games    |            | 20        | false   |
      | 5  | Private Match       | User2    |          | arduino    | 50        | true    |
      | 6  | Lone Project        | User3    | isolated |            | 1         | false   |

  Scenario: Show similar projects from other creators and exclude own projects
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    Then the element "#recommended-projects__similar" should be visible
    And I should see 2 "#recommended-projects__similar .project-list__project"
    And I should see "Similar projects"
    And I should see "Arduino Match" in the "#recommended-projects__similar" element
    And I should see "Games Match" in the "#recommended-projects__similar" element
    And I should not see "Source Game" in the "#recommended-projects__similar" element
    And I should not see "Same Author Project" in the "#recommended-projects__similar" element
    And I should not see "Private Match" in the "#recommended-projects__similar" element

  Scenario: Hide the similar projects section when no similar projects exist
    Given I am on "/app/project/6"
    And I wait for the page to be loaded
    Then the element "#recommended-projects__similar" should not be visible
    And I should not see "Similar projects"
