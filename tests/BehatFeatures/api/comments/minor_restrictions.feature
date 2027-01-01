Feature: Minor users cannot read or post comments

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email      |
      | 1  | AdultUser | false    | not_required   |                   |
      | 2  | MinorUser | true     | granted        | parent@test.at    |
    And there are projects:
      | id | name     | owned by  |
      | 1  | project1 | AdultUser |
      | 2  | project2 | MinorUser |
    And there are comments:
      | id                                   | project_id | user_id | text          | upload_date         | parent_id                            |
      | 00000000-0000-0000-0000-000000000010 | 1          | 1       | first comment | 2013-01-01 12:00:00 |                                      |
      | 00000000-0000-0000-0000-000000000020 | 1          | 1       | first reply   | 2013-01-02 12:00:00 | 00000000-0000-0000-0000-000000000010 |

  Scenario: Adult user can post a comment
    Given I use a valid JWT Bearer token for "AdultUser"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "message": "Hello from adult"
      }
    """
    And I request "POST" "/api/projects/1/comments"
    Then the response status code should be "201"

  Scenario: Minor user cannot post a comment
    Given I use a valid JWT Bearer token for "MinorUser"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "message": "Hello from minor"
      }
    """
    And I request "POST" "/api/projects/1/comments"
    Then the response status code should be "403"

  Scenario: Adult user can read comments and replies
    Given I use a valid JWT Bearer token for "AdultUser"
    When I request "GET" "/api/projects/1/comments"
    Then the response status code should be "200"
    And the client response should contain "first comment"
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/replies"
    Then the response status code should be "200"
    And the client response should contain "first reply"

  Scenario: Minor user gets no project comments
    Given I use a valid JWT Bearer token for "MinorUser"
    When I request "GET" "/api/projects/1/comments"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"
    And the JSON response field "has_more" should be "false"

  Scenario: Minor user gets no replies
    Given I use a valid JWT Bearer token for "MinorUser"
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/replies"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"

  Scenario: Minor user cannot translate a comment
    Given I use a valid JWT Bearer token for "MinorUser"
    When I request "GET" "/api/comments/00000000-0000-0000-0000-000000000010/translation?target_language=de"
    Then the response status code should be "404"

  Scenario: Minor project owner is not notified about a comment
    Given I use a valid JWT Bearer token for "AdultUser"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "message": "Nice project"
      }
    """
    And I request "POST" "/api/projects/2/comments"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "MinorUser"
    When I request "GET" "/api/notifications?type=comment"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"

  Scenario: Minor studio member is not notified about a comment
    Given there are users:
      | id | name        |
      | 3  | AdultMember |
    And there are studios:
      | id | name    |
      | 1  | Studio1 |
    And there are studio users:
      | id | user        | studio_name | role   |
      | 1  | AdultUser   | Studio1     | admin  |
      | 2  | MinorUser   | Studio1     | member |
      | 3  | AdultMember | Studio1     | member |
    And I use a valid JWT Bearer token for "AdultUser"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "message": "Nice studio"
      }
    """
    And I request "POST" "/api/studios/1/comments"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "AdultMember"
    When I request "GET" "/api/notifications?type=studio"
    Then the response status code should be "200"
    And the client response should contain "Studio1"
    Given I use a valid JWT Bearer token for "MinorUser"
    When I request "GET" "/api/notifications?type=studio"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"
