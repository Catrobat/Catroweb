@api @followers
Feature: Minor users take no part in following

  The web pages offer no follow button to a minor or on a minor's profile. The API refuses both too.

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email   |
      | 1  | AdultUser | false    | not_required   |                |
      | 2  | OtherUser | false    | not_required   |                |
      | 3  | MinorUser | true     | granted        | parent@test.at |

  Scenario: A minor cannot follow another user
    Given I use a valid JWT Bearer token for "MinorUser"
    And I request "POST" "/api/users/1/follow"
    Then the response status code should be "403"
    When I request "GET" "/api/users/1/followers"
    Then the JSON response field "total_followers" should be "0"

  Scenario: Nobody can follow a minor
    Given I use a valid JWT Bearer token for "AdultUser"
    And I request "POST" "/api/users/3/follow"
    Then the response status code should be "403"
    When I request "GET" "/api/users/3/followers"
    Then the JSON response field "total_followers" should be "0"

  Scenario: A minor can still unfollow a user they followed before
    Given there are followers:
      | name      | following |
      | MinorUser | AdultUser |
    And I use a valid JWT Bearer token for "MinorUser"
    When I request "DELETE" "/api/users/1/unfollow"
    Then the response status code should be "204"
