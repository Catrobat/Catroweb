@api @studio
Feature: List studios

  Background:
    Given there are users:
      | id | name  |
      | 1  | Admin |
      | 2  | User1 |
    And there are studios:
      | id | name    | description     | is_public |
      | 1  | Studio1 | First studio    | true      |
      | 2  | Studio2 | Second studio   | true      |
      | 3  | Studio3 | Private studio  | false     |
    And there are studio users:
      | id | user  | studio_name | role  |
      | 1  | Admin | Studio1     | admin |
      | 2  | Admin | Studio2     | admin |
      | 3  | Admin | Studio3     | admin |

  Scenario: List all studios including private (invite-only)
    When I GET "/api/studios"
    Then the response status code should be "200"
    And the client response should contain "Studio1"
    And the client response should contain "Studio2"
    And the client response should contain "has_more"

  Scenario: List studios with limit
    When I GET "/api/studios?limit=1"
    Then the response status code should be "200"
    And the client response should contain "has_more"

  Scenario: Private (invite-only) studios are included in public list
    When I GET "/api/studios?limit=50"
    Then the response status code should be "200"
    And the client response should contain "Studio1"
    And the client response should contain "Studio2"
    And the client response should contain "Studio3"

  Scenario: Authenticated user also sees private (invite-only) studios in list
    Given I use a valid JWT Bearer token for "User1"
    When I GET "/api/studios?limit=50"
    Then the response status code should be "200"
    And the client response should contain "Studio3"

  Scenario: Paging does not repeat a studio when one is created between two pages
    When I GET "/api/studios?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"Studio3"'
    And I save the next_cursor from the response
    Given there are studios:
      | id | name    | created_on          |
      | 4  | Studio4 | 2026-01-01 12:00:00 |
    When I request page 2 with the saved cursor at "/api/studios?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"Studio2"'

  Scenario: Paging follows the creation date, then the id
    Given there are studios:
      | id | name   | created_on          |
      | 0  | Newest | 2026-01-01 12:00:00 |
    When I GET "/api/studios?limit=1"
    Then the JSON response field "data.0.name" should be '"Newest"'
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/studios?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"Studio3"'
    And the JSON response field "data.1.name" should be '"Studio2"'

  Scenario: Invalid cursor returns 400
    When I GET "/api/studios?cursor=invalid!!"
    Then the response status code should be "400"
