@api @user
Feature: GDPR personal data export

  Background:
    Given there are users:
      | name     | password | id |
      | Catrobat | 12345    | 1  |
      | User1    | vwxyz    | 2  |
    And there are followers:
      | name     | following |
      | User1    | Catrobat  |
    And there are projects:
      | id        | name       | owned by | version | private | visible |
      | isxs-adkt | MyProject  | Catrobat | 0.8.5   | false   | true    |
    And there are comments:
      | id | user     | project_id | text          |
      | 10 | Catrobat | isxs-adkt  | First comment |
    And I wait 500 milliseconds

  Scenario: Successfully export personal data
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/users/me/data-export"
    Then the response status code should be "200"
    And the client response should contain "exported_at"
    And the client response should contain "profile"
    And the client response should contain "Catrobat"
    And the client response should contain "projects"
    And the client response should contain "MyProject"
    And the client response should contain "comments"
    And the client response should contain "First comment"
    And the client response should contain "followers"
    And the client response should contain "User1"
    And the client response should contain "reactions"
    And the client response should contain "following"
    And the client response should contain "created_at"

  Scenario: Export contains date of birth, parent email, reports, notifications and studio memberships
    Given there are users:
      | name  | password | id | date_of_birth | parent_email   | consent_status |
      | Minor | 12345    | 3  | 2015-03-04    | parent@test.at | granted        |
    And there are studios:
      | id | name          | description | is_public |
      | 1  | Export Studio | a studio    | true      |
    And there are studio users:
      | id | user  | studio_id | role   |
      | 1  | Minor | 1         | member |
    And there are moderation reports:
      | id                                   | reporter | content_type | content_id | category | state | created_at          | note        |
      | 00000000-0000-0000-0000-000000000021 | Minor    | project      | isxs-adkt  | spam     | new   | 2024-01-01 10:00:00 | I reported  |
    And there are catro notifications:
      | id                                   | user  | type    | title        | message       | created_at          | seen |
      | 00000000-0000-0000-0000-0000000000a1 | Minor | default | Notice title | Notice body   | 2024-01-02 10:00:00 | 0    |
    And I use a valid JWT Bearer token for "Minor"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/users/me/data-export"
    Then the response status code should be "200"
    And the JSON response field "profile.date_of_birth" should be '"2015-03-04"'
    And the JSON response field "profile.parent_email" should be '"parent@test.at"'
    And the JSON response field "profile.consent_status" should be '"granted"'
    And the JSON response field "reports.0.content_id" should be '"isxs-adkt"'
    And the JSON response field "reports.0.category" should be '"spam"'
    And the JSON response field "reports.0.state" should be '"new"'
    And the JSON response field "reports.0.note" should be '"I reported"'
    And the JSON response field "notifications.0.title" should be '"Notice title"'
    And the JSON response field "notifications.0.message" should be '"Notice body"'
    And the JSON response field "studios.0.studio_name" should be '"Export Studio"'
    And the JSON response field "studios.0.role" should be '"member"'
    And the JSON response field "studios.0.status" should be '"active"'

  Scenario: Export data requires authentication
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/users/me/data-export"
    Then the response status code should be "401"

  Scenario: Export data with invalid token returns 401
    Given I use an invalid JWT Bearer token
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/users/me/data-export"
    Then the response status code should be "401"
