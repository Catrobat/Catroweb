@api @studio
Feature: A studio is handed over when its last admin deletes their account

  Background:
    Given there are users:
      | id | name   |
      | 1  | Admin  |
      | 2  | Pupil  |
      | 3  | Banned |
    And there are studios:
      | id | name    | description | is_public |
      | 1  | Studio1 | Test studio | true      |
    And there are studio users:
      | id | user   | studio_name | role   | status | created_on          |
      | 1  | Admin  | Studio1     | admin  | active | 2026-01-01 12:00:00 |
      | 2  | Banned | Studio1     | member | banned | 2026-01-02 12:00:00 |
    And I use a valid JWT Bearer token for "Pupil"
    And I POST "/api/studios/1/join"
    And the response status code should be "200"

  Scenario: A member becomes the admin, and others can join again
    Given I use a valid JWT Bearer token for "Admin"
    When I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Pupil"
    When I GET "/api/studios/1"
    Then the response status code should be "200"
    And the JSON response field "user_role" should be '"admin"'
    Given there are users:
      | id | name |
      | 4  | Late |
    And I use a valid JWT Bearer token for "Late"
    When I POST "/api/studios/1/join"
    Then the response status code should be "200"

  Scenario: Nothing changes while there is another admin
    Given there are users:
      | id | name      |
      | 5  | Assistant |
    And there are studio users:
      | id | user      | studio_name | role  |
      | 5  | Assistant | Studio1     | admin |
    And I use a valid JWT Bearer token for "Admin"
    When I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Pupil"
    When I GET "/api/studios/1"
    Then the response status code should be "200"
    And the JSON response field "user_role" should be '"member"'
