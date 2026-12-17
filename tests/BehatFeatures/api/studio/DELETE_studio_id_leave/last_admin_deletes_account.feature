@api @studio
Feature: A studio is handed over when its last admin deletes their account

  Background:
    Given there are users:
      | id | name   | enabled |
      | 1  | Admin  | true    |
      | 2  | Newer  | true    |
      | 3  | Oldest | true    |
      | 4  | Banned | true    |
    And there are studios:
      | id | name    | description | is_public |
      | 1  | Studio1 | Test studio | true      |
    And there are studio users:
      | id | user   | studio_name | role   | status | created_on          |
      | 1  | Admin  | Studio1     | admin  | active | 2026-01-01 12:00:00 |
      | 2  | Banned | Studio1     | member | banned | 2026-01-02 12:00:00 |
      | 3  | Newer  | Studio1     | member | active | 2026-03-01 12:00:00 |
      | 4  | Oldest | Studio1     | member | active | 2026-02-01 12:00:00 |

  Scenario: The member who has been there the longest becomes the admin, and others can join again
    Given I use a valid JWT Bearer token for "Admin"
    When I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Oldest"
    When I GET "/api/studios/1"
    Then the response status code should be "200"
    And the JSON response field "user_role" should be '"admin"'
    Given I use a valid JWT Bearer token for "Newer"
    When I GET "/api/studios/1"
    Then the JSON response field "user_role" should be '"member"'
    Given there are users:
      | id | name |
      | 5  | Late |
    And I use a valid JWT Bearer token for "Late"
    When I POST "/api/studios/1/join"
    Then the response status code should be "200"

  Scenario: Nothing changes while there is another admin
    Given there are users:
      | id | name      |
      | 6  | Assistant |
    And there are studio users:
      | id | user      | studio_name | role  |
      | 5  | Assistant | Studio1     | admin |
    And I use a valid JWT Bearer token for "Admin"
    When I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Oldest"
    When I GET "/api/studios/1"
    Then the JSON response field "user_role" should be '"member"'
