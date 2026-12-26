@api @projects
Feature: Get recommended project based on a specific project

  Background:
    Given there are users:
      | id | name     | password |
      | 1  | Catrobat | 123456   |
      | 2  | User1    | 123456   |
    And there are projects:
      | id | name      |
      | 1  | project 1 |

  Scenario: Invalid Request Header
    Given I have a request header "HTTP_ACCEPT" with value "invalid"
    When I request "GET" "/api/projects/1/recommendations?category=similar"
    Then the response status code should be "406"

  Scenario: Not found
    When I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/0/recommendations?category=similar"
    Then the response status code should be "404"

  Scenario: Get similar projects
    When I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/1/recommendations?category=similar"
    Then the response status code should be "200"

  Scenario: Invalid cursor returns bad request for similar projects
    When I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/1/recommendations?category=similar&cursor=invalid"
    Then the response status code should be "400"

  Scenario: Get similar projects ranked by extensions, tags, and bricks with keyset pagination
    Given there are users:
      | id | name  | password |
      | 3  | User2 | 123456   |
    And there are tags:
      | internal_title |
      | arcade         |
    And there are extensions:
      | internal_title |
      | arduino        |
    And there are projects:
      | id | name           | owned by | tags   | extensions | downloads | private |
      | 10 | SourceProj     | Catrobat | arcade | arduino    | 5         | false   |
      | 11 | SameAuthorProj | Catrobat | arcade | arduino    | 500       | false   |
      | 12 | PrivateProj    | User1    | arcade | arduino    | 400       | true    |
      | 13 | ExtProj        | User1    |        | arduino    | 2         | false   |
      | 14 | TagHighDlProj  | User2    | arcade |            | 50        | false   |
      | 15 | BrickMatchProj | User2    |        |            | 90        | false   |
    And there are project code statistics:
      | project_id | brick_counts |
      | 10         | SetXBrick:1  |
      | 15         | SetXBrick:4  |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/10/recommendations?category=similar&limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"ExtProj"'
    And the JSON response field "data.1.name" should be '"TagHighDlProj"'
    And the JSON response field "has_more" should be "true"
    And the client response should not contain "SourceProj"
    And the client response should not contain "SameAuthorProj"
    And the client response should not contain "PrivateProj"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects/10/recommendations?category=similar&limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"BrickMatchProj"'
    And the JSON response field "has_more" should be "false"
    And the client response should not contain "ExtProj"
    And the client response should not contain "TagHighDlProj"
