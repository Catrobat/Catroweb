@web @debug
Feature: Using a release app I should not see debug projects

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | Other    |
    And there are projects:
      | id | name          | owned by | downloads | views | upload time      | version | debug |
      | 1  | program 1     | Catrobat | 3         | 12    | 01.01.2013 12:00 | 0.9.10  | false |
      | 2  | program 2     | Catrobat | 333       | 9     | 22.04.2014 13:00 | 0.9.10  | false |
      | 3  | debug program | Catrobat | 450       | 80    | 01.04.2019 09:00 | 1.0.12  | true  |
      | 4  | program 4     | Catrobat | 133       | 33    | 01.01.2012 13:00 | 0.9.10  | false |

  Scenario: Viewing homepage with debug app
    Given I use a debug build of the Catroid app
    And I am on homepage
    And I wait for the page to be loaded
    Then one of the "#home-projects__trending .project-list__project__name" elements should contain "program 1"
    Then one of the "#home-projects__trending .project-list__project__name" elements should contain "program 2"
    Then one of the "#home-projects__trending .project-list__project__name" elements should contain "debug program"
    Then one of the "#home-projects__trending .project-list__project__name" elements should contain "program 4"
    Then one of the "#home-projects__popular .project-list__project__name" elements should contain "program 1"
    Then one of the "#home-projects__popular .project-list__project__name" elements should contain "program 2"
    Then one of the "#home-projects__popular .project-list__project__name" elements should contain "debug program"
    Then one of the "#home-projects__popular .project-list__project__name" elements should contain "program 4"

  Scenario: Viewing homepage with release app
    Given I use a release build of the Catroid app
    And I am on homepage
    And I wait for the page to be loaded
    Then one of the "#home-projects__trending .project-list__project__name" elements should contain "program 1"
    Then one of the "#home-projects__trending .project-list__project__name" elements should contain "program 2"
    Then none of the "#home-projects__trending .project-list__project__name" elements should contain "debug program"
    Then one of the "#home-projects__trending .project-list__project__name" elements should contain "program 4"
    Then one of the "#home-projects__popular .project-list__project__name" elements should contain "program 1"
    Then one of the "#home-projects__popular .project-list__project__name" elements should contain "program 2"
    Then none of the "#home-projects__popular .project-list__project__name" elements should contain "debug program"
    Then one of the "#home-projects__popular .project-list__project__name" elements should contain "program 4"

  Scenario: Viewing profile with debug app
    Given I use a debug build of the Catroid app
    And I log in as "Catrobat" with the password "123456"
    And I am on "/app/user"
    And I wait for the page to be loaded
    Then I should see "program 1"
    And I should see "program 2"
    And I should see "debug program"
    And I should see "program 4"

  Scenario: Viewing profile with release app
    Given I use a release build of the Catroid app
    And I log in as "Catrobat" with the password "123456"
    And I am on "/app/user"
    And I wait for the page to be loaded
    Then I should see "program 1"
    And I should see "program 2"
    # The owner sees their own debug projects with any client
    And I should see "debug program"
    And I should see "program 4"

  Scenario: Viewing program marked as debug using debug app
    Given I use a debug build of the Catroid app
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    And I should see "debug program"

  Scenario: Viewing program marked as debug using release app
    Given I use a release build of the Catroid app
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    And I should not see "debug program"
    And I should be on "/app/"

  Scenario: The owner sees their debug project with any client, marked as such
    Given I use a release build of the Catroid app
    And I log in as "Catrobat" with the password "123456"
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    Then I should see "debug program"
    And the element "#debug-build-notice" should be visible

  Scenario: Other users don't see someone's debug project
    Given I use a release build of the Catroid app
    And I log in as "Other" with the password "123456"
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    Then I should not see "debug program"
    And I should be on "/app/"

  Scenario: A debug build sees debug projects without the owner notice
    Given I use a debug build of the Catroid app
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    Then I should see "debug program"
    And the element "#debug-build-notice" should not exist
