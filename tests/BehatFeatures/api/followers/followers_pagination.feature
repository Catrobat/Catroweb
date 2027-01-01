@api @followers
Feature: Cursor pagination for followers and following

  Background:
    Given there are users:
      | id | name      |
      | 1  | Catrobat  |
      | 2  | Alice     |
      | 3  | Bob       |
      | 4  | Charlie   |
      | 5  | Unrelated |
    And there are followers:
      | name     | following           |
      | Catrobat | Charlie, Bob, Alice |
      | Charlie  | Catrobat            |
      | Bob      | Catrobat            |
      | Alice    | Catrobat            |
    And I have a request header "HTTP_ACCEPT" with value "application/json"

  Scenario Outline: Each page resumes after the last returned user
    When I request "GET" "/api/users/1/<list>?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.id" should be '"2"'
    And the JSON response field "data.1.id" should be '"3"'
    And the JSON response should not have field "data.2"
    And the JSON response field "total_followers" should be "3"
    And the JSON response field "total_following" should be "3"
    And the JSON response field "has_more" should be "true"
    # Base64 of the escaped username and ID, ":Bob|3".
    And the JSON response field "next_cursor" should be '"OkJvYnwz"'
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/users/1/<list>?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.id" should be '"4"'
    And the JSON response should not have field "data.1"
    And the JSON response field "has_more" should be "false"
    And the JSON response field "next_cursor" should be "null"

    Examples:
      | list      |
      | followers |
      | following |

  Scenario Outline: Empty cursor returns the first page
    When I request "GET" "/api/users/1/<list>?limit=2&cursor="
    Then the response status code should be "200"
    And the JSON response field "data.0.id" should be '"2"'
    And the JSON response field "data.1.id" should be '"3"'
    And the JSON response should not have field "data.2"
    And the JSON response field "total_followers" should be "3"
    And the JSON response field "total_following" should be "3"
    And the JSON response field "has_more" should be "true"
    And the JSON response field "next_cursor" should be '"OkJvYnwz"'

    Examples:
      | list      |
      | followers |
      | following |

  Scenario Outline: Empty lists and pages larger than the result have no cursor
    When I request "GET" "/api/users/5/<list>"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"
    And the JSON response field "next_cursor" should be "null"
    And the JSON response field "has_more" should be "false"
    When I request "GET" "/api/users/1/<list>?limit=50"
    Then the response status code should be "200"
    And the JSON response field "data.2.id" should be '"4"'
    And the JSON response should not have field "data.3"
    And the JSON response field "next_cursor" should be "null"
    And the JSON response field "has_more" should be "false"

    Examples:
      | list      |
      | followers |
      | following |

  Scenario Outline: Invalid pagination parameters return 400
    When I request "GET" "/api/users/1/<list>?<query>"
    Then the response status code should be "400"
    And the JSON response field "error.code" should be "400"
    And the JSON response field "error.type" should be '"bad_request"'

    Examples:
      | list      | query                       |
      | followers | cursor=not-base64           |
      | following | cursor=bm9kZWxpbWl0ZXI       |
      | followers | cursor=OkJvYnxpbnZhbGlkL2lk |
      | following | cursor%5B%5D=invalid        |
      | following | limit=0                     |
      | followers | limit=51                    |
      | following | limit=51                    |
      | followers | limit=2.5                   |
      | following | limit=2oops                 |
      | followers | limit%5B%5D=1               |

  Scenario: The default page is capped at 20 users
    Given 22 users follow:
      | id | name          |
      | 10 | PopularPlayer |
    When I request "GET" "/api/users/10/followers"
    Then the response status code should be "200"
    And the JSON response field "total_followers" should be "21"
    And the JSON response field "has_more" should be "true"
    And the JSON response field "data.19.username" should be '"User8"'
    And the JSON response should not have field "data.20"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/users/10/followers"
    Then the response status code should be "200"
    And the JSON response field "data.0.username" should be '"User9"'
    And the JSON response should not have field "data.1"
    And the JSON response field "has_more" should be "false"
    And the JSON response field "next_cursor" should be "null"