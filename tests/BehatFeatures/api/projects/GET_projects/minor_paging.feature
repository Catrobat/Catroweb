@api @projects
Feature: Minors page through public project lists without losing pages to hidden projects

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email   |
      | 1  | Creator   | false    | not_required   |                |
      | 2  | MinorUser | true     | granted        | parent@test.at |
    And there are projects:
      | id | name     | owned by  | not_for_kids | upload time      | views | downloads | private | language version | popularity |
      | 1  | OldSafe  | Creator   | 0            | 01.01.2026 10:00 | 10    | 10        | false   | 0.999            | 10        |
      | 2  | MidAdult | Creator   | 1            | 02.01.2026 10:00 | 20    | 20        | false   | 0.999            | 20        |
      | 3  | NewSafe  | Creator   | 0            | 03.01.2026 10:00 | 30    | 30        | false   | 0.999            | 30        |
      | 4  | Opened   | Creator   | 0            | 04.01.2026 10:00 | 40    | 40        | true    | 0.999            | 40        |
      | 5  | OwnAdult | MinorUser | 1            | 31.12.2025 10:00 | 5     | 5         | true    | 0.999            | 5         |
    And I use a valid JWT Bearer token for "MinorUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"

  Scenario Outline: A hidden project inside the first page does not end a category early
    When I request "GET" "/api/projects?category=<category>&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"NewSafe"'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects?category=<category>&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"OldSafe"'
    And the JSON response field "has_more" should be "false"
    And the client response should not contain "MidAdult"

    Examples:
      | category        |
      | recent          |
      | most_viewed     |
      | most_downloaded |

  Scenario: A hidden project inside the first page does not end the popular category early
    When I request "GET" "/api/projects?category=popular&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"NewSafe"'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects?category=popular&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"OldSafe"'
    And the JSON response field "has_more" should be "false"
    And the client response should not contain "MidAdult"

  Scenario: A hidden project inside the first page does not end the featured list early
    Given there are flavors:
      | id | name       |
      | 1  | pocketcode |
    And following projects are featured:
      | name     | active | priority | ios_only | flavor     |
      | OldSafe  | 1      | 1        | no       | pocketcode |
      | MidAdult | 1      | 2        | no       | pocketcode |
      | NewSafe  | 1      | 3        | no       | pocketcode |
    When I request "GET" "/api/projects/featured?limit=1"
    Then the response status code should be "200"
    And the client response should contain "NewSafe"
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects/featured?limit=1"
    Then the response status code should be "200"
    And the client response should contain "OldSafe"
    And the client response should not contain "MidAdult"
    And the JSON response field "has_more" should be "false"

  Scenario: A hidden project inside the first page does not end "more from this user" early
    When I request "GET" "/api/projects/4/recommendations?category=more_from_user&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"NewSafe"'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects/4/recommendations?category=more_from_user&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"OldSafe"'
    And the JSON response field "has_more" should be "false"
    And the client response should not contain "MidAdult"

  Scenario: A hidden project inside the first page does not end the brick examples early
    Given there are project code statistics:
      | project_id | brick_counts |
      | 1          | SetXBrick:1  |
      | 2          | SetXBrick:1  |
      | 3          | SetXBrick:1  |
    When I request "GET" "/api/docs/reference/bricks/SetXBrick/projects?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"NewSafe"'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/docs/reference/bricks/SetXBrick/projects?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"OldSafe"'
    And the JSON response field "has_more" should be "false"
    And the client response should not contain "MidAdult"

  Scenario: Minors still get their own not-for-kids projects
    Given there are projects:
      | id | name      | owned by  | not_for_kids | upload time      |
      | 6  | OwnPublic | MinorUser | 1            | 05.01.2026 10:00 |
    When I request "GET" "/api/projects?category=recent&limit=10"
    Then the response status code should be "200"
    And the client response should contain "OwnPublic"
    And the client response should not contain "MidAdult"

  Scenario: A hidden project inside the first page does not end "similar" recommendations early
    Given there are projects:
      | id | name      | owned by  | not_for_kids | upload time      |
      | 6  | OwnPublic | MinorUser | 0            | 05.01.2026 10:00 |
    And there are project code statistics:
      | project_id | brick_counts |
      | 1          | SetXBrick:1  |
      | 2          | SetXBrick:1  |
      | 3          | SetXBrick:1  |
      | 6          | SetXBrick:1  |
    When I request "GET" "/api/projects/6/recommendations?category=similar&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"NewSafe"'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects/6/recommendations?category=similar&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"OldSafe"'
    And the JSON response field "has_more" should be "false"
    And the client response should not contain "MidAdult"
