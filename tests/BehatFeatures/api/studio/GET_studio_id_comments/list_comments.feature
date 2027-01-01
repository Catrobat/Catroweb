@api @studio
Feature: List studio comments

  Background:
    Given there are users:
      | id | name       |
      | 1  | Admin      |
      | 2  | Member     |
      | 3  | Non-member |
    And there are studios:
      | id | name           | description     | is_public |
      | 1  | Studio1        | Test studio     | true      |
      | 2  | PrivateStudio  | Private studio  | false     |
    And there are studio users:
      | id | user   | studio_name   | role   |
      | 1  | Admin  | Studio1       | admin  |
      | 2  | Member | Studio1       | member |
      | 3  | Admin  | PrivateStudio | admin  |
    And there are studio comments:
      | user   | studio_name | comment      |
      | Admin  | Studio1     | Hello world  |
      | Member | Studio1     | Nice studio  |

  Scenario: List comments in a studio
    Given I use a valid JWT Bearer token for "Non-member"
    When I GET "/api/studios/1/comments"
    Then the response status code should be "200"
    And the client response should contain "Hello world"
    And the client response should contain "Nice studio"
    And the client response should contain "has_more"

  Scenario: Hidden and deleted comments and their replies are not listed or counted
    Given there are studio comments:
      | id                                   | user   | studio_name | comment        | auto_hidden | is_deleted | parent_id                            |
      | 6a1e2b3c-0000-4000-8000-000000000001 | Member | Studio1     | Hidden spam    | true        | false      |                                      |
      | 6a1e2b3c-0000-4000-8000-000000000002 | Member | Studio1     | Deleted remark | false       | true       |                                      |
      | 6a1e2b3c-0000-4000-8000-000000000003 | Admin  | Studio1     | Reply to spam  | false       | false      | 6a1e2b3c-0000-4000-8000-000000000001 |
    And I use a valid JWT Bearer token for "Non-member"
    When I GET "/api/studios/1/comments"
    Then the response status code should be "200"
    And the client response should contain "Hello world"
    And the client response should contain "Nice studio"
    And the client response should not contain "Hidden spam"
    And the client response should not contain "Deleted remark"
    And the client response should not contain "Reply to spam"
    When I GET "/api/studios/1"
    Then the response status code should be "200"
    And the JSON response field "comments_count" should be "2"

  Scenario: List comments of non-existent studio returns 404
    When I GET "/api/studios/nonexistent/comments"
    Then the response status code should be "404"

  Scenario: List comments with limit
    Given I use a valid JWT Bearer token for "Non-member"
    When I GET "/api/studios/1/comments?limit=1"
    Then the response status code should be "200"
    And the client response should contain "has_more"

  Scenario: Response contains comment details
    Given I use a valid JWT Bearer token for "Non-member"
    When I GET "/api/studios/1/comments"
    Then the response status code should be "200"
    And the client response should contain "username"
    And the client response should contain "created_at"

  Scenario: Invalid cursor returns 400
    When I GET "/api/studios/1/comments?cursor=invalid!!"
    Then the response status code should be "400"

  Scenario: Non-member cannot list comments of a private studio
    Given I use a valid JWT Bearer token for "Non-member"
    When I GET "/api/studios/2/comments"
    Then the response status code should be "403"

  Scenario: Unauthenticated user cannot list comments of a private studio
    When I GET "/api/studios/2/comments"
    Then the response status code should be "403"

  Scenario: Member of private studio can list comments
    Given I use a valid JWT Bearer token for "Admin"
    When I GET "/api/studios/2/comments"
    Then the response status code should be "200"

  Scenario: Comments show the current name of an author who renamed the account
    Given I use a valid JWT Bearer token for "Member"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "username": "Renamed"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Renamed"
    When I GET "/api/studios/1/comments"
    Then the response status code should be "200"
    And the client response should contain "Nice studio"
    And the client response should contain "Renamed"

  Scenario: Paging continues after the last comment of a page was deleted
    Given there are studios:
      | id | name    | is_public |
      | 3  | Studio3 | true      |
    And there are studio users:
      | id | user  | studio_name | role  |
      | 4  | Admin | Studio3     | admin |
    And there are studio comments:
      | id                                   | user  | studio_name | comment        | upload_date         |
      | 6a1e2b3c-0000-4000-8000-000000000001 | Admin | Studio3     | Newest comment | 2026-01-03 12:00:00 |
      | 6a1e2b3c-0000-4000-8000-000000000002 | Admin | Studio3     | Middle comment | 2026-01-02 12:00:00 |
      | 6a1e2b3c-0000-4000-8000-000000000003 | Admin | Studio3     | Oldest comment | 2026-01-01 12:00:00 |
    And I use a valid JWT Bearer token for "Admin"
    When I GET "/api/studios/3/comments?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.1.message" should be '"Middle comment"'
    And I save the next_cursor from the response
    When I request "DELETE" "/api/studios/3/comments/6a1e2b3c-0000-4000-8000-000000000002"
    Then the response status code should be "204"
    When I request page 2 with the saved cursor at "/api/studios/3/comments?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.message" should be '"Oldest comment"'
    And the client response should not contain "Newest comment"

  Scenario: Guests get no comments of a public studio
    When I GET "/api/studios/1/comments"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"
    And the JSON response field "has_more" should be "false"

  Scenario: Minors get no studio comments
    Given there are users:
      | id | name  | is_minor | consent_status | parent_email   |
      | 4  | Minor | true     | granted        | parent@test.at |
    And I use a valid JWT Bearer token for "Minor"
    When I GET "/api/studios/1/comments"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"
    And the JSON response field "has_more" should be "false"
