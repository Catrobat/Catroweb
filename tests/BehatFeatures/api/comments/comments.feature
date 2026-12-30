Feature: Comments API

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | User2    |
    And there are projects:
      | id | name     | owned by | description   | credit   |
      | 1  | project1 | Catrobat | mydescription | mycredit |
    And there are comments:
      | id                                   | project_id | user_id | text            | upload_date         | parent_id                            |
      | 00000000-0000-0000-0000-000000000010 | 1          | 1       | first comment   | 2013-01-01 12:00:00 |                                      |
      | 00000000-0000-0000-0000-000000000011 | 1          | 2       | second comment  | 2013-01-02 12:00:00 |                                      |
      | 00000000-0000-0000-0000-000000000012 | 1          | 2       | third comment   | 2013-01-03 12:00:00 |                                      |
      | 00000000-0000-0000-0000-000000000020 | 1          | 2       | reply comment 1 | 2013-01-04 12:00:00 | 00000000-0000-0000-0000-000000000010 |
      | 00000000-0000-0000-0000-000000000021 | 1          | 1       | reply comment 2 | 2013-01-05 12:00:00 | 00000000-0000-0000-0000-000000000010 |

  # ---------------------------------------------------------------------------
  # GET /api/projects/{id}/comments
  # ---------------------------------------------------------------------------

  Scenario: Get project comments with cursor pagination returns newest first
    Given I use a valid JWT Bearer token for "User2"
    And I request "GET" "/api/projects/1/comments?limit=2"
    Then the response status code should be "200"
    And the response should be in json format
    And the client response should contain "has_more"
    And the client response should contain "next_cursor"
    And the client response should contain "third comment"
    And the client response should contain "second comment"

  Scenario: Listed comments include the avatar of an author with a profile picture
    Given there are users:
      | id | name    | avatar_key |
      | 3  | Painter | painter-1  |
    And there are comments:
      | id                                   | project_id | user_id | text           | upload_date         |
      | 00000000-0000-0000-0000-000000000030 | 1          | 3       | painted        | 2013-01-06 12:00:00 |
    And I use a valid JWT Bearer token for "User2"
    When I request "GET" "/api/projects/1/comments?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.message" should be '"painted"'
    And the client response should contain "thumb"

  Scenario: Listed comments show the current name of an author who renamed the account
    Given I use a valid JWT Bearer token for "User2"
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
    When I request "GET" "/api/projects/1/comments?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.message" should be '"third comment"'
    And the JSON response field "data.0.user.username" should be '"Renamed"'

  Scenario: The reply count leaves out auto-hidden replies
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000021 |
    And I use a valid JWT Bearer token for "User2"
    When I request "GET" "/api/projects/1/comments"
    Then the response status code should be "200"
    And the JSON response field "data.2.message" should be '"first comment"'
    And the JSON response field "data.2.reply_count" should be '1'

  Scenario: The reply count includes deleted replies, which are still listed
    Given I use a valid JWT Bearer token for "Catrobat"
    When I request "DELETE" "/api/comments/00000000-0000-0000-0000-000000000021"
    Then the response status code should be "204"
    When I request "GET" "/api/projects/1/comments"
    Then the response status code should be "200"
    And the JSON response field "data.2.message" should be '"first comment"'
    And the JSON response field "data.2.reply_count" should be '2'

  Scenario: Get project comments returns 404 for non-existent project
    Given I request "GET" "/api/projects/9999/comments"
    Then the response status code should be "404"

  Scenario: Get project comments returns 400 for an invalid cursor
    Given I request "GET" "/api/projects/1/comments?cursor=!!!invalid!!!"
    Then the response status code should be "400"

  Scenario: A guest gets no project comments
    When I request "GET" "/api/projects/1/comments?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"
    And the JSON response field "has_more" should be "false"

  # ---------------------------------------------------------------------------
  # GET /api/comments/{id}/replies
  # ---------------------------------------------------------------------------

  Scenario: Get comment replies with cursor pagination returns newest first
    Given I use a valid JWT Bearer token for "User2"
    And I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/replies?limit=1"
    Then the response status code should be "200"
    And the response should be in json format
    And the client response should contain "reply comment 2"

  Scenario: Get replies returns 404 for non-existent comment
    Given I request "GET" "/api/comments/00000000-0000-0000-0000-000000009999/replies"
    Then the response status code should be "404"

  Scenario: Public caller cannot access replies for a hidden comment
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/replies?limit=1"
    Then the response status code should be "404"

  Scenario: Owner can access replies for a hidden comment
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    And I use a valid JWT Bearer token for "Catrobat"
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/replies?limit=1"
    Then the response status code should be "200"

  Scenario: Admin can access replies for a hidden comment
    Given there are admins:
      | name  |
      | Admin |
    And the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    And I use a valid JWT Bearer token for "Admin"
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/replies?limit=1"
    Then the response status code should be "200"

  Scenario: A guest gets no replies
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/replies"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"
    And the JSON response field "has_more" should be "false"

  # ---------------------------------------------------------------------------
  # GET /api/comments/{id}/translation
  # ---------------------------------------------------------------------------

  Scenario: A guest cannot translate a comment
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/translation?target_language=de"
    Then the response status code should be "404"

  Scenario: Public caller cannot translate a hidden comment
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/translation?target_language=de"
    Then the response status code should be "404"

  Scenario: Owner can translate a hidden comment
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    And I use a valid JWT Bearer token for "Catrobat"
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/translation?target_language=de"
    Then the response status code should be "200"

  Scenario: Admin can translate a hidden comment
    Given there are admins:
      | name  |
      | Admin |
    And the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    And I use a valid JWT Bearer token for "Admin"
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/translation?target_language=de"
    Then the response status code should be "200"

  # ---------------------------------------------------------------------------
  # POST /api/projects/{id}/comments
  # ---------------------------------------------------------------------------

  Scenario: Create a comment
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {
        "message": "new comment"
      }
      """
    When I request "POST" "/api/projects/1/comments"
    Then the response status code should be "201"
    And the client response should contain "new comment"
    And the client response should contain "approved"

  Scenario: Create a comment requires authentication
    Given I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {
        "message": "unauthenticated comment"
      }
      """
    When I request "POST" "/api/projects/1/comments"
    Then the response status code should be "401"

  Scenario: Create a comment returns 404 for non-existent project
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {
        "message": "hello"
      }
      """
    When I request "POST" "/api/projects/9999/comments"
    Then the response status code should be "404"

  Scenario: Non-owner cannot reply to a hidden parent comment
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    And I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {
        "message": "hidden parent reply should fail",
        "parent_id": "00000000-0000-0000-0000-000000000010"
      }
      """
    When I request "POST" "/api/projects/1/comments"
    Then the response status code should be "404"

  Scenario: Owner can reply to a hidden parent comment
    Given the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {
        "message": "owner hidden parent reply",
        "parent_id": "00000000-0000-0000-0000-000000000010"
      }
      """
    When I request "POST" "/api/projects/1/comments"
    Then the response status code should be "201"

  Scenario: Admin can reply to a hidden parent comment
    Given there are admins:
      | name  |
      | Admin |
    And the comments are auto-hidden:
      | id                                   |
      | 00000000-0000-0000-0000-000000000010 |
    And I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {
        "message": "admin hidden parent reply",
        "parent_id": "00000000-0000-0000-0000-000000000010"
      }
      """
    When I request "POST" "/api/projects/1/comments"
    Then the response status code should be "201"

  Scenario: Cannot reply to a deleted parent comment
    Given I use a valid JWT Bearer token for "Catrobat"
    When I request "DELETE" "/api/comments/00000000-0000-0000-0000-000000000010"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {
        "message": "deleted parent reply should fail",
        "parent_id": "00000000-0000-0000-0000-000000000010"
      }
      """
    When I request "POST" "/api/projects/1/comments"
    Then the response status code should be "404"

  Scenario: Cannot reply to an existing reply comment
    Given I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {
        "message": "nested reply should fail",
        "parent_id": "00000000-0000-0000-0000-000000000020"
      }
      """
    When I request "POST" "/api/projects/1/comments"
    Then the response status code should be "400"

  # ---------------------------------------------------------------------------
  # DELETE /api/comments/{id}
  # ---------------------------------------------------------------------------

  Scenario: Delete a comment
    Given I use a valid JWT Bearer token for "Catrobat"
    When I request "DELETE" "/api/comments/00000000-0000-0000-0000-000000000010"
    Then the response status code should be "204"
    And the response content must be empty

  Scenario: Deleting a comment removes its notification, but not those of other comments
    Given there are catro notifications:
      | user     | type    | commentID                            |
      | Catrobat | comment | 00000000-0000-0000-0000-000000000011 |
      | Catrobat | comment | 00000000-0000-0000-0000-000000000012 |
    And I use a valid JWT Bearer token for "User2"
    When I request "DELETE" "/api/comments/00000000-0000-0000-0000-000000000011"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Catrobat"
    When I request "GET" "/api/notifications/count"
    Then the response status code should be "200"
    And the JSON response field "comment" should be '1'

  Scenario: Delete a comment requires authentication
    When I request "DELETE" "/api/comments/00000000-0000-0000-0000-000000000010"
    Then the response status code should be "401"

  Scenario: Delete a comment returns 404 for non-existent comment
    Given I use a valid JWT Bearer token for "Catrobat"
    When I request "DELETE" "/api/comments/00000000-0000-0000-0000-000000009999"
    Then the response status code should be "404"

  Scenario: Delete a comment by another user returns 403
    Given I use a valid JWT Bearer token for "User2"
    When I request "DELETE" "/api/comments/00000000-0000-0000-0000-000000000010"
    Then the response status code should be "403"

  # ---------------------------------------------------------------------------
  # POST /api/comments/{id}/report
  # ---------------------------------------------------------------------------

  Scenario: Report a comment
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/comments/00000000-0000-0000-0000-000000000011/report"
    Then the response status code should be "201"

  Scenario: Report a comment requires authentication
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/comments/00000000-0000-0000-0000-000000000011/report"
    Then the response status code should be "401"

  Scenario: Report a comment returns 404 for non-existent comment
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/comments/00000000-0000-0000-0000-000000009999/report"
    Then the response status code should be "404"
