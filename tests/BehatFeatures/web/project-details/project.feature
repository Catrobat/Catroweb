@web @project_page
Feature: As a visitor I want to see a project page

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name      | description    | owned by | private |
      | 1  | project 1 | my description | Catrobat | false   |
      | 2  | project 2 | my description | Catrobat | true    |

  Scenario: Search engines may index a public project, but not a private one
    Given I am on "/app/project/1"
    Then the element "meta[name='robots']" should not exist
    When I am on "/app/project/2"
    Then the element "meta[name='robots']" should exist

  Scenario: Viewing project page
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    Then I should see "project 1"
    And I wait for the element "#description" to contain "my description"
    Then I should see "Description"
    And I should see "my description"
    Then I should see "Notes and credits"
    And I wait for the element "#credits" to contain "No notes and credits available."
    And I should see "No notes and credits available."
    And I should see "Download"
#    And I should see "Remix Graph"
#    And I should see "Download as app"
    And I should see "Catrobat"
    And I should see "Statistics"
    And I should see "Code View"

  Scenario: Viewing the uploader's profile page
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    And I click "#project-owner-username"
    And I wait for the page to be loaded
    Then I should be on "/app/user/1"

  Scenario: On the project page there should be all buttons visible to web and android
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    Then I should see "Download"
#    And I should see "Remix Graph"
#    And I should see "Download as app"
    And I should see "Statistics"
    And I should see "Code View"
