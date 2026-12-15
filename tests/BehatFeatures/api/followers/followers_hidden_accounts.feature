@api @followers
Feature: Follower and following lists leave out accounts whose profile is not found

  Background:
    Given there are users:
      | id | name      | enabled | profile_hidden | consent_status | scratch_user_id |
      | 1  | Catrobat  | true    | false          | not_required   |                 |
      | 2  | Visible   | true    | false          | granted        |                 |
      | 3  | Suspended | true    | true           | not_required   |                 |
      | 4  | Disabled  | false   | false          | not_required   |                 |
      | 5  | Pending   | true    | false          | pending        |                 |
      | 6  | Revoked   | true    | false          | revoked        |                 |
      | 7  | Scratcher | false   | false          | not_required   | 42              |
    And there are followers:
      | name      | following                                                       |
      | Catrobat  | Visible, Suspended, Disabled, Pending, Revoked, Scratcher       |
      | Visible   | Catrobat                                                        |
      | Suspended | Catrobat                                                        |
      | Disabled  | Catrobat                                                        |
      | Pending   | Catrobat                                                        |
      | Revoked   | Catrobat                                                        |
    And I have a request header "HTTP_ACCEPT" with value "application/json"

  Scenario: Followers lists only accounts with a readable profile
    When I request "GET" "/api/users/1/followers"
    Then the response status code should be "200"
    And the JSON response field "total_followers" should be "1"
    And the JSON response field "total_following" should be "2"
    And the JSON response field "data.0.username" should be '"Visible"'
    And the client response should not contain "Suspended"
    And the client response should not contain "Disabled"
    And the client response should not contain "Pending"
    And the client response should not contain "Revoked"

  Scenario: Following lists only accounts with a readable profile, Scratch authors included
    When I request "GET" "/api/users/1/following"
    Then the response status code should be "200"
    And the JSON response field "total_following" should be "2"
    And the JSON response field "total_followers" should be "1"
    And the JSON response field "data.0.username" should be '"Scratcher"'
    And the JSON response field "data.1.username" should be '"Visible"'
    And the client response should not contain "Suspended"
    And the client response should not contain "Disabled"
    And the client response should not contain "Pending"
    And the client response should not contain "Revoked"

  Scenario: Hidden accounts are excluded from subsequent pages
    When I request "GET" "/api/users/1/following?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.username" should be '"Scratcher"'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/users/1/following?limit=1"
    Then the response status code should be "200"
    And the JSON response field "data.0.username" should be '"Visible"'
    And the JSON response field "total_following" should be "2"
    And the JSON response field "has_more" should be "false"
    And the JSON response field "next_cursor" should be "null"
