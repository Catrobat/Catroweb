@api @projects @reactions
Feature: Project reactions API

  Background:
    Given there are users:
      | id | name       | password | verified | profile_hidden |
      | 1  | Catrobat   | 123456   | true     | false          |
      | 2  | OtherUser  | 123456   | true     | false          |
      | 3  | ThirdUser  | 123456   | true     | false          |
      | 4  | Unverified | 123456   | false    | false          |
      | 5  | Suspended  | 123456   | true     | true           |
    And there are projects:
      | id | name       | owned by  | visible |
      | 1  | Project1   | Catrobat  | true    |
      | 2  | Project2   | OtherUser | true    |
      | 3  | PrivatePrj | Catrobat  | false   |
    And there are project reactions:
      | project | user      | type      |
      | 2       | Catrobat  | thumbs_up |
      | 2       | ThirdUser | love      |

  # === POST /api/projects/{id}/reaction - Add reaction ===

  Scenario: Add a thumbs_up reaction to a project
    Given I use a valid JWT Bearer token for "OtherUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "thumbs_up"
      }
    """
    And I request "POST" "/api/projects/1/reaction"
    Then the response status code should be "201"
    And the client response should contain "thumbs_up"
    And the client response should contain "total"
    And the client response should contain "user_reactions"

  Scenario: Add a love reaction to a project
    Given I use a valid JWT Bearer token for "OtherUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "love"
      }
    """
    And I request "POST" "/api/projects/1/reaction"
    Then the response status code should be "201"
    And the client response should contain "love"
    And the client response should contain "total"

  Scenario: Add a smile reaction to a project
    Given I use a valid JWT Bearer token for "OtherUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "smile"
      }
    """
    And I request "POST" "/api/projects/1/reaction"
    Then the response status code should be "201"
    And the client response should contain "smile"
    And the client response should contain "total"

  Scenario: Add a wow reaction to a project
    Given I use a valid JWT Bearer token for "OtherUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "wow"
      }
    """
    And I request "POST" "/api/projects/1/reaction"
    Then the response status code should be "201"
    And the client response should contain "wow"
    And the client response should contain "total"

  Scenario: Adding a reaction without authentication returns 401
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "thumbs_up"
      }
    """
    And I request "POST" "/api/projects/1/reaction"
    Then the response status code should be "401"

  Scenario: An unverified user cannot react
    Given I use a valid JWT Bearer token for "Unverified"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "thumbs_up"
      }
    """
    And I request "POST" "/api/projects/1/reaction"
    Then the response status code should be "403"
    And the client response should contain "Email verification required."

  Scenario: A suspended user cannot react
    Given I use a valid JWT Bearer token for "Suspended"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "thumbs_up"
      }
    """
    And I request "POST" "/api/projects/1/reaction"
    Then the response status code should be "403"
    And the client response should contain "Your account has been suspended."

  Scenario: Adding a reaction with invalid type returns 422
    Given I use a valid JWT Bearer token for "OtherUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "invalid_type"
      }
    """
    And I request "POST" "/api/projects/1/reaction"
    Then the response status code should be "422"

  Scenario: Adding a reaction to a non-existent project returns 404
    Given I use a valid JWT Bearer token for "OtherUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "thumbs_up"
      }
    """
    And I request "POST" "/api/projects/999/reaction"
    Then the response status code should be "404"

  Scenario: Adding a reaction to a non-visible project returns 404 for non-owner
    Given I use a valid JWT Bearer token for "OtherUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "thumbs_up"
      }
    """
    And I request "POST" "/api/projects/3/reaction"
    Then the response status code should be "404"

  Scenario: Adding a reaction to a project hidden by moderation returns 404 for non-owner
    Given the project "Project2" is auto-hidden
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "love"
      }
    """
    And I request "POST" "/api/projects/2/reaction"
    Then the response status code should be "404"

  Scenario: Admins can read the reactions of a non-visible project, but not react to it
    Given there are users:
      | id | name  | role       |
      | 6  | Admin | ROLE_ADMIN |
    And I use a valid JWT Bearer token for "Admin"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    When I request "GET" "/api/projects/3/reactions"
    Then the response status code should be "200"
    Given I have the following JSON request body:
    """
      {
        "type": "thumbs_up"
      }
    """
    When I request "POST" "/api/projects/3/reaction"
    Then the response status code should be "404"

  Scenario: Adding a duplicate reaction returns 409 (already exists)
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "type": "thumbs_up"
      }
    """
    And I request "POST" "/api/projects/2/reaction"
    Then the response status code should be "409"

  # === DELETE /api/projects/{id}/reaction - Remove reaction ===

  Scenario: Remove a reaction from a project
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "DELETE" "/api/projects/2/reaction?type=thumbs_up"
    Then the response status code should be "204"

  Scenario: Removing a reaction without authentication returns 401
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "DELETE" "/api/projects/2/reaction?type=thumbs_up"
    Then the response status code should be "401"

  Scenario: Removing a reaction with invalid type returns 400
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "DELETE" "/api/projects/2/reaction?type=invalid_type"
    Then the response status code should be "400"

  Scenario: Removing a non-existent reaction returns 204 (idempotent)
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "DELETE" "/api/projects/1/reaction?type=thumbs_up"
    Then the response status code should be "204"

  Scenario Outline: A reaction can still be removed after the project was hidden
    Given <hidden>
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "DELETE" "/api/projects/2/reaction?type=thumbs_up"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "OtherUser"
    When I request "GET" "/api/projects/2/reactions"
    Then the response status code should be "200"
    And the JSON response field "thumbs_up" should be "0"
    And the JSON response field "love" should be "1"

    Examples:
      | hidden                                |
      | the project "Project2" is auto-hidden |
      | project "Project2" is not visible     |

  Scenario: Removing a non-existent reaction from a hidden project returns 404
    Given I use a valid JWT Bearer token for "OtherUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "DELETE" "/api/projects/3/reaction?type=thumbs_up"
    Then the response status code should be "404"

  Scenario: Removing a reaction from a non-existent project returns 404
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "DELETE" "/api/projects/999/reaction?type=thumbs_up"
    Then the response status code should be "404"

  # === GET /api/projects/{id}/reactions - Get reaction summary ===

  Scenario: Get reaction summary for a project
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/2/reactions"
    Then the response status code should be "200"
    And the client response should contain "total"
    And the client response should contain "thumbs_up"
    And the client response should contain "love"

  Scenario: Get reaction summary includes user reactions when authenticated
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/2/reactions"
    Then the response status code should be "200"
    And the client response should contain "user_reactions"
    And the client response should contain "thumbs_up"

  Scenario: Get reaction summary for a project with no reactions
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/1/reactions"
    Then the response status code should be "200"
    And the client response should contain "total"

  Scenario: Get reaction summary for non-existent project returns 404
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/999/reactions"
    Then the response status code should be "404"

  Scenario: Get reaction summary for non-visible project returns 404 for non-owner
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/3/reactions"
    Then the response status code should be "404"

  Scenario: Owner can get reaction summary for non-visible project
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/3/reactions"
    Then the response status code should be "200"

  Scenario Outline: Reactions of a project hidden by moderation are only for its owner and admins
    Given there are users:
      | id | name  | role       |
      | 6  | Admin | ROLE_ADMIN |
    And the project "Project2" is auto-hidden
    And I use a valid JWT Bearer token for "<viewer>"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/2/reactions"
    Then the response status code should be "<status>"
    When I request "GET" "/api/projects/2/reactions/users"
    Then the response status code should be "<status>"

    Examples:
      | viewer    | status |
      | OtherUser | 200    |
      | Admin     | 200    |
      | ThirdUser | 404    |

  Scenario: Guests can't read the reactions of a project hidden by moderation
    Given the project "Project2" is auto-hidden
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/2/reactions"
    Then the response status code should be "404"
    When I request "GET" "/api/projects/2/reactions/users"
    Then the response status code should be "404"

  # === GET /api/projects/{id}/reactions/users - Get reaction users ===

  Scenario: Get users who reacted to a project
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/2/reactions/users"
    Then the response status code should be "200"
    And the client response should contain "data"
    And the client response should contain "has_more"

  Scenario: Get users with limit parameter
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/2/reactions/users?limit=1"
    Then the response status code should be "200"
    And the client response should contain "data"
    And the client response should contain "next_cursor"

  Scenario: The limit counts users, not their reactions
    Given there are project reactions:
      | project | user     | type  |
      | 2       | Catrobat | smile |
      | 2       | Catrobat | love  |
      | 2       | Catrobat | wow   |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/2/reactions/users?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.user.username" should be '"Catrobat"'
    And the JSON response field "data.0.types" should be '["thumbs_up","smile","love","wow"]'
    And the JSON response field "data.1.user.username" should be '"ThirdUser"'
    And the JSON response field "data.1.types" should be '["love"]'
    And the JSON response field "has_more" should be "false"

  Scenario: A user with several reactions is not split across two pages
    Given there are project reactions:
      | project | user     | type  |
      | 2       | Catrobat | smile |
      | 2       | Catrobat | love  |
      | 2       | Catrobat | wow   |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/2/reactions/users?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.user.username" should be '"Catrobat"'
    And the JSON response field "data.0.types" should be '["thumbs_up","smile","love","wow"]'
    And the JSON response should not have field "data.1"
    And the JSON response field "has_more" should be "true"
    And the JSON response field "next_cursor" should be '"1"'
    When I request "GET" "/api/projects/2/reactions/users?limit=1&cursor=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.user.username" should be '"ThirdUser"'
    And the JSON response field "data.0.types" should be '["love"]'
    And the JSON response should not have field "data.1"
    And the JSON response field "has_more" should be "false"

  Scenario: Accounts without a public profile are not listed among the users who reacted
    Given there are users:
      | id | name      | enabled | consent_status |
      | 6  | Disabled  | false   | not_required   |
      | 7  | NoConsent | true    | pending        |
      | 8  | Revoked   | true    | revoked        |
    And there are project reactions:
      | project | user      | type      |
      | 2       | Suspended | thumbs_up |
      | 2       | Disabled  | smile     |
      | 2       | NoConsent | love      |
      | 2       | Revoked   | wow       |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/2/reactions/users?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.user.username" should be '"Catrobat"'
    And the JSON response field "data.1.user.username" should be '"ThirdUser"'
    And the JSON response should not have field "data.2"
    And the JSON response field "has_more" should be "false"

  Scenario: Get users filtered by reaction type
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/2/reactions/users?type=love"
    Then the response status code should be "200"
    And the client response should contain "ThirdUser"
    And the client response should not contain "Catrobat"

  Scenario: Get reaction users for non-existent project returns 404
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/999/reactions/users"
    Then the response status code should be "404"

  Scenario: Get reaction users for non-visible project returns 404 for non-owner
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/3/reactions/users"
    Then the response status code should be "404"
