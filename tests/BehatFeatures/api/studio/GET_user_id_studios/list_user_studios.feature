@api @studio
Feature: List the studios of a user

  Background:
    Given there are users:
      | id | name  |
      | 1  | User1 |
    And there are studios:
      | id | name    |
      | 1  | Studio1 |
      | 2  | Studio2 |
      | 3  | Studio3 |
    And there are studio users:
      | id                                   | user  | studio_name | role   | created_on          |
      | 6a1e2b3c-0000-4000-8000-000000000001 | User1 | Studio3     | member | 2026-01-03 12:00:00 |
      | 6a1e2b3c-0000-4000-8000-000000000002 | User1 | Studio2     | member | 2026-01-02 12:00:00 |
      | 6a1e2b3c-0000-4000-8000-000000000003 | User1 | Studio1     | member | 2026-01-01 12:00:00 |

  Scenario: Paging continues after the user left the last studio of a page
    Given I use a valid JWT Bearer token for "User1"
    When I GET "/api/users/1/studios?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.1.name" should be '"Studio2"'
    And I save the next_cursor from the response
    When I request "DELETE" "/api/studios/2/leave"
    Then the response status code should be "204"
    When I request page 2 with the saved cursor at "/api/users/1/studios?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"Studio1"'
    And the client response should not contain "Studio3"

  Scenario: Invalid cursor returns 400
    When I GET "/api/users/1/studios?cursor=invalid!!"
    Then the response status code should be "400"
