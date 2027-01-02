@api @studio
Feature: List studio activities

  Background:
    Given there are users:
      | id | name   |
      | 1  | Admin  |
      | 2  | Leaver |
      | 3  | Newest |
    And there are studios:
      | id | name    |
      | 1  | Studio1 |
    And there are studio users:
      | activity_id                          | user   | studio_name | role   | created_on          |
      | f0000000-0000-4000-8000-000000000001 | Admin  | Studio1     | admin  | 2026-01-01 12:00:00 |
      | 80000000-0000-4000-8000-000000000002 | Leaver | Studio1     | member | 2026-02-01 12:00:00 |
      | 00000000-0000-4000-8000-000000000003 | Newest | Studio1     | member | 2026-03-01 12:00:00 |

  Scenario: Activities are listed newest first and paged with a cursor
    Given I use a valid JWT Bearer token for "Admin"
    When I GET "/api/studios/1/activities?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.username" should be '"Newest"'
    And the JSON response field "data.1.username" should be '"Leaver"'
    And the JSON response field "has_more" should be 'true'
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/studios/1/activities?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.username" should be '"Admin"'
    And the JSON response field "has_more" should be 'false'

  Scenario: Paging goes on after the activity the cursor names when its user has deleted their account
    Given I use a valid JWT Bearer token for "Admin"
    And I GET "/api/studios/1/activities?limit=2"
    And the JSON response field "data.1.username" should be '"Leaver"'
    And I save the next_cursor from the response
    And I use a valid JWT Bearer token for "Leaver"
    And I request "DELETE" "/api/users/me"
    And the response status code should be "204"
    And I use a valid JWT Bearer token for "Admin"
    When I request page 2 with the saved cursor at "/api/studios/1/activities?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.username" should be '"Admin"'
    And the client response should not contain "Newest"

  Scenario Outline: A cursor that names no position is rejected
    Given I use a valid JWT Bearer token for "Admin"
    When I GET "/api/studios/1/activities?cursor=<cursor>"
    Then the response status code should be "400"

    Examples:
      | cursor     |
      | invalid!!  |
      | bm8tZGF0ZQ |
