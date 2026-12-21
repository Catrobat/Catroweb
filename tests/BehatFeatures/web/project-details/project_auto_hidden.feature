@web @project_page
Feature: The owner of a project hidden by moderation can still appeal on its page

  Background:
    Given there are users:
      | id | name     | password |
      | 1  | Catrobat | 123456   |
    And there are projects:
      | id | name     | owned by | description   |
      | 1  | project1 | Catrobat | mydescription |
    And the project "project1" is auto-hidden

  Scenario: The appeal button opens the appeal dialog
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    # filled from GET /api/projects/{id}, after which the page binds the appeal button
    And I wait for the element "#details-views" to contain "views"
    When I click "#btn-appeal-project"
    Then I wait for the element ".swal2-popup" to be visible
