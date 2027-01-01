Feature: Comment count of a project in the API

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | User2    |
    And there are projects:
      | id | name     | owned by |
      | 1  | project1 | Catrobat |
    And there are comments:
      | id                                   | project_id | user_id | text           | parent_id                            |
      | 00000000-0000-0000-0000-000000000010 | 1          | 1       | first comment  |                                      |
      | 00000000-0000-0000-0000-000000000011 | 1          | 2       | second comment |                                      |
      | 00000000-0000-0000-0000-000000000020 | 1          | 2       | first reply    | 00000000-0000-0000-0000-000000000010 |

  Scenario: Visible comments and replies are counted
    When I request "GET" "/api/projects/1"
    Then the response status code should be "200"
    And the JSON response field "comments" should be '3'
    When I request "GET" "/api/projects?attributes=id,comments"
    Then the response status code should be "200"
    And the JSON response field "data.0.comments" should be '3'

  Scenario: An auto-hidden comment is not counted
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000011 |
    When I request "GET" "/api/projects/1"
    Then the response status code should be "200"
    And the JSON response field "comments" should be '2'
    When I request "GET" "/api/projects?attributes=id,comments"
    Then the response status code should be "200"
    And the JSON response field "data.0.comments" should be '2'

  Scenario: The replies to an auto-hidden comment are not counted, as they can't be opened either
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    When I request "GET" "/api/projects/1"
    Then the response status code should be "200"
    And the JSON response field "comments" should be '1'
    When I request "GET" "/api/projects?attributes=id,comments"
    Then the response status code should be "200"
    And the JSON response field "data.0.comments" should be '1'

  Scenario: A deleted comment is not counted, but the replies to it still are
    Given I use a valid JWT Bearer token for "Catrobat"
    When I request "DELETE" "/api/comments/00000000-0000-0000-0000-000000000010"
    Then the response status code should be "204"
    When I request "GET" "/api/projects/1"
    Then the response status code should be "200"
    And the JSON response field "comments" should be '2'
    When I request "GET" "/api/projects?attributes=id,comments"
    Then the response status code should be "200"
    And the JSON response field "data.0.comments" should be '2'
