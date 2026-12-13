@api @studio
Feature: Remove a project from a studio

  Background:
    Given there are users:
      | id | name   |
      | 1  | Admin  |
      | 2  | Member |
      | 3  | Guest  |
    And there are projects:
      | id | name     | owned by |
      | 1  | Project1 | Member   |
    And there are studios:
      | id | name    | description  | is_public |
      | 1  | Studio1 | Test studio  | true      |
    And there are studio users:
      | id | user   | studio_name | role   |
      | 1  | Admin  | Studio1     | admin  |
      | 2  | Member | Studio1     | member |
    And there are studio projects:
      | user   | studio_name | project_name |
      | Member | Studio1     | Project1     |

  Scenario: Unauthenticated user cannot remove project
    When I DELETE "/api/studios/1/projects/1"
    Then the response status code should be "401"

  Scenario: Non-member cannot remove project
    Given I use a valid JWT Bearer token for "Guest"
    When I DELETE "/api/studios/1/projects/1"
    Then the response status code should be "403"

  Scenario: Admin removes project
    Given I use a valid JWT Bearer token for "Admin"
    When I DELETE "/api/studios/1/projects/1"
    Then the response status code should be "204"

  Scenario: Project owner removes their own project
    Given I use a valid JWT Bearer token for "Member"
    When I DELETE "/api/studios/1/projects/1"
    Then the response status code should be "204"

  Scenario: Remove non-existent project returns 404
    Given I use a valid JWT Bearer token for "Admin"
    When I DELETE "/api/studios/1/projects/nonexistent"
    Then the response status code should be "404"

  Scenario: Remove from non-existent studio returns 404
    Given I use a valid JWT Bearer token for "Admin"
    When I DELETE "/api/studios/nonexistent/projects/1"
    Then the response status code should be "404"

  Scenario: Member removing another users project returns 403
    Given there are users:
      | id | name    |
      | 4  | Member2 |
    And there are studio users:
      | id | user    | studio_name | role   |
      | 4  | Member2 | Studio1     | member |
    Given I use a valid JWT Bearer token for "Member2"
    When I DELETE "/api/studios/1/projects/1"
    Then the response status code should be "403"

  Scenario: Project owner who is not a member removes their own project
    Given there are projects:
      | id | name     | owned by |
      | 2  | Project2 | Guest    |
    And there are studio projects:
      | user   | studio_name | project_name |
      | Member | Studio1     | Project2     |
    And I use a valid JWT Bearer token for "Guest"
    When I DELETE "/api/studios/1/projects/2"
    Then the response status code should be "204"
    When I DELETE "/api/studios/1/projects/2"
    Then the response status code should be "404"

  Scenario: Project owner who is not a member cannot remove another user's project
    Given there are projects:
      | id | name     | owned by |
      | 2  | Project2 | Guest    |
    And there are studio projects:
      | user   | studio_name | project_name |
      | Member | Studio1     | Project2     |
    And I use a valid JWT Bearer token for "Guest"
    When I DELETE "/api/studios/1/projects/1"
    Then the response status code should be "403"

  Scenario: Project owner who is not a member removes their project from a private studio
    Given there are studios:
      | id | name    | description    | is_public |
      | 2  | Studio2 | Private studio | false     |
    And there are studio users:
      | id | user   | studio_name | role   |
      | 3  | Member | Studio2     | admin  |
    And there are projects:
      | id | name     | owned by |
      | 2  | Project2 | Guest    |
    And there are studio projects:
      | user   | studio_name | project_name |
      | Member | Studio2     | Project1     |
      | Member | Studio2     | Project2     |
    And I use a valid JWT Bearer token for "Guest"
    When I DELETE "/api/studios/2/projects/1"
    Then the response status code should be "403"
    When I DELETE "/api/studios/2/projects/nonexistent"
    Then the response status code should be "403"
    When I DELETE "/api/studios/2/projects/2"
    Then the response status code should be "204"
