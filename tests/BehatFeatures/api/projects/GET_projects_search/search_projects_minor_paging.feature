@api @projects
Feature: Minors page through search results without losing pages to hidden projects

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email   |
      | 1  | Creator   | false    | not_required   |                |
      | 2  | MinorUser | true     | granted        | parent@test.at |
    And there are projects:
      | id | name          | owned by | not_for_kids |
      | 1  | RocketAdult   | Creator  | 1            |
      | 2  | RocketSafeOne | Creator  | 0            |
      | 3  | RocketSafeTwo | Creator  | 0            |
    And I wait for the search index to be updated
    And I use a valid JWT Bearer token for "MinorUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"

  # With limit 1 every page moves on by one result, so the three results take three pages, in any order.
  Scenario: A hidden project does not end the search results early
    When I request "GET" "/api/projects/search?query=Rocket&limit=1"
    Then the response status code should be "200"
    And the client response should not contain "RocketAdult"
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects/search?query=Rocket&limit=1"
    Then the response status code should be "200"
    And the client response should not contain "RocketAdult"
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects/search?query=Rocket&limit=1"
    Then the response status code should be "200"
    And the client response should not contain "RocketAdult"
    And the JSON response field "has_more" should be "false"
