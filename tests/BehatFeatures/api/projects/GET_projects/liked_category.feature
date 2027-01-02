@api @projects
Feature: Get the projects the signed-in user reacted to

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email   |
      | 1  | Creator   | false    | not_required   |                |
      | 2  | Fan       | false    | not_required   |                |
      | 3  | MinorUser | true     | granted        | parent@test.at |
      | 4  | NewUser   | false    | not_required   |                |
    And there are tags:
      | id | internal_title |
      | 1  | game           |
    And there are extensions:
      | id | internal_title |
      | 1  | phiro          |
    And there are projects:
      | id | name       | owned by | not_for_kids | upload time      | private | visible | tags | extensions |
      | 1  | LikedFirst | Creator  | 0            | 05.01.2026 10:00 | false   | true    | game | phiro      |
      | 2  | LikedLast  | Creator  | 0            | 01.01.2026 10:00 | false   | true    | game |            |
      | 3  | LikedTwice | Creator  | 0            | 03.01.2026 10:00 | false   | true    |      | phiro      |
      | 4  | Adult      | Creator  | 1            | 02.01.2026 10:00 | false   | true    |      |            |
      | 5  | Private    | Creator  | 0            | 02.01.2026 10:00 | true    | true    | game | phiro      |
      | 6  | Hidden     | Creator  | 0            | 02.01.2026 10:00 | false   | false   | game | phiro      |
      | 7  | NotLiked   | Creator  | 0            | 06.01.2026 10:00 | false   | true    | game | phiro      |
    And there are project reactions:
      | user      | project | type      | created at       |
      | Fan       | 1       | thumbs_up | 01.02.2026 12:00 |
      | Fan       | 3       | smile     | 02.02.2026 12:00 |
      | Fan       | 4       | wow       | 03.02.2026 12:00 |
      | Fan       | 3       | love      | 04.02.2026 12:00 |
      | Fan       | 2       | love      | 05.02.2026 12:00 |
      | Fan       | 5       | love      | 06.02.2026 12:00 |
      | Fan       | 6       | love      | 07.02.2026 12:00 |
      | MinorUser | 1       | love      | 01.02.2026 12:00 |
      | MinorUser | 4       | love      | 02.02.2026 12:00 |
      | MinorUser | 3       | love      | 03.02.2026 12:00 |
      | Creator   | 7       | love      | 08.02.2026 12:00 |
    And I have a request header "HTTP_ACCEPT" with value "application/json"

  Scenario: The latest reaction comes first
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/projects?category=liked&attributes=name"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[{"name":"LikedLast"},{"name":"LikedTwice"},{"name":"Adult"},{"name":"LikedFirst"}]'
    And the JSON response field "has_more" should be "false"

  Scenario: Several reactions to one project take up one place of a page
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/projects?category=liked&attributes=name&limit=2"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[{"name":"LikedLast"},{"name":"LikedTwice"}]'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects?category=liked&attributes=name&limit=2"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[{"name":"Adult"},{"name":"LikedFirst"}]'
    And the JSON response field "has_more" should be "false"

  Scenario: A not-for-kids project inside the first page does not end the list of a minor early
    Given I use a valid JWT Bearer token for "MinorUser"
    When I request "GET" "/api/projects?category=liked&attributes=name&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[{"name":"LikedTwice"}]'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects?category=liked&attributes=name&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[{"name":"LikedFirst"}]'
    And the JSON response field "has_more" should be "false"

  Scenario Outline: The list can be filtered by tag and extension
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/projects?category=liked&attributes=name&<filter>"
    Then the response status code should be "200"
    And the JSON response field "data" should be '<projects>'

    Examples:
      | filter                   | projects                                      |
      | tag=game                 | [{"name":"LikedLast"},{"name":"LikedFirst"}]  |
      | extension=phiro          | [{"name":"LikedTwice"},{"name":"LikedFirst"}] |
      | tag=game&extension=phiro | [{"name":"LikedFirst"}]                       |

  Scenario: Paging a filtered list skips the projects without the tag
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/projects?category=liked&attributes=name&tag=game&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[{"name":"LikedLast"}]'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects?category=liked&attributes=name&tag=game&limit=1"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[{"name":"LikedFirst"}]'
    And the JSON response field "has_more" should be "false"

  Scenario: The list is empty for a user without reactions
    Given I use a valid JWT Bearer token for "NewUser"
    When I request "GET" "/api/projects?category=liked"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"

  Scenario: The list is empty for a guest
    When I request "GET" "/api/projects?category=liked"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"

  Scenario: An invalid cursor is refused
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/projects?category=liked&cursor=invalid"
    Then the response status code should be "400"
