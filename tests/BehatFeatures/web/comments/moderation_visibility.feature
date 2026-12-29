@web @project_page
Feature: Comment moderation visibility on detail page

  Background:
    Given there are users:
      | id | name         | admin |
      | 1  | Owner        | false |
      | 2  | OtherUser    | false |
      | 3  | Admin        | true  |
      | 4  | ApprovedUser | false |
    And there are projects:
      | id | name    | owned by |
      | 1  | project | Owner    |
    And there are comments:
      | id                                   | project_id | user_id | text                     | upload_date         | parent_id |
      | 00000000-0000-0000-0000-000000000010 | 1          | 1       | hidden owner comment     | 2013-01-01 12:00:00 |           |
      | 00000000-0000-0000-0000-000000000020 | 1          | 4       | approved user root       | 2013-01-02 12:00:00 |           |

  Scenario: Hidden comment detail route is blocked for non-owner non-admin
    Given the comment "00000000-0000-0000-0000-000000000010" is auto-hidden
    And I log in as "OtherUser"
    And I am on "/app/project/comment/00000000-0000-0000-0000-000000000010"
    And I wait for the page to be loaded
    Then the url should match "/app/?$"

  Scenario: Hidden comment detail route is accessible to owner
    Given the comment "00000000-0000-0000-0000-000000000010" is auto-hidden
    And I log in as "Owner"
    And I am on "/app/project/comment/00000000-0000-0000-0000-000000000010"
    And I wait for the page to be loaded
    Then the url should match "/app/project/comment/00000000-0000-0000-0000-000000000010$"
    And I should see "hidden owner comment"

  Scenario: Hidden comment detail route is accessible to admin
    Given the comment "00000000-0000-0000-0000-000000000010" is auto-hidden
    And I log in as "Admin"
    And I am on "/app/project/comment/00000000-0000-0000-0000-000000000010"
    And I wait for the page to be loaded
    Then the url should match "/app/project/comment/00000000-0000-0000-0000-000000000010$"
    And I should see "hidden owner comment"

  Scenario: Comment detail route of a studio comment leads to the studio
    Given there are studios:
      | id | name    | description | is_public |
      | 1  | Studio1 | Test studio | true      |
    And there are studio users:
      | id | user  | studio_name | role  |
      | 1  | Owner | Studio1     | admin |
    And there are studio comments:
      | id                                   | user  | studio_name | comment        |
      | 6a1e2b3c-0000-4000-8000-000000000001 | Owner | Studio1     | studio comment |
    And I log in as "Admin"
    And I am on "/app/project/comment/6a1e2b3c-0000-4000-8000-000000000001"
    And I wait for the page to be loaded
    Then the url should match "/app/studio/1$"

  Scenario: Report button is hidden on detail page for comments by approved users
    Given the users are approved:
      | name         |
      | ApprovedUser |
    And I log in as "OtherUser"
    And I am on "/app/project/comment/00000000-0000-0000-0000-000000000020"
    And I wait for the page to be loaded
    Then the element "#comment-report-button-00000000-0000-0000-0000-000000000020" should not exist

  Scenario: Guests are sent from the comment detail route to the login and back to the comment
    Given I am on "/app/project/comment/00000000-0000-0000-0000-000000000020"
    And I wait for the page to be loaded
    Then I should be on "/app/login"
    And I should not see "approved user root"
    When I fill in "_username" with "OtherUser"
    And I fill in "_password" with "123456"
    And I press "Login"
    And I wait for the page to be loaded
    Then the url should match "/app/project/comment/00000000-0000-0000-0000-000000000020$"
    And I should see "approved user root"

  Scenario: Minors are sent from the comment detail route to the project
    Given there are users:
      | id | name  | is_minor | consent_status | parent_email   |
      | 5  | Minor | true     | granted        | parent@test.at |
    And I log in as "Minor"
    And I am on "/app/project/comment/00000000-0000-0000-0000-000000000020"
    And I wait for the page to be loaded
    Then the url should match "/app/project/1$"
    And I should not see "approved user root"
