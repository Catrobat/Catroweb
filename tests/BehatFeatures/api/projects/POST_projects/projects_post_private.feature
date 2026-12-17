@api @projects @upload
Feature: Uploads don't publish private projects

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | Fan      |
    And there are followers:
      | name | following |
      | Fan  | Catrobat  |

  Scenario: A private project stays private when the app uploads a new version
    Given there are projects:
      | id | name | owned by | private |
      | 1  | test | Catrobat | true    |
    And I am "Catrobat"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    And the JSON response field "id" should be '"1"'
    And the JSON response field "private" should be 'true'
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/?category=recent"
    Then the response status code should be "200"
    And the client response should not contain "test"
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/notifications?type=follow"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[]'

  Scenario: Followers are not told about a project uploaded as private
    Given I am "Catrobat"
    And I have a parameter "private" with value "true"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    And the JSON response field "private" should be 'true'
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/notifications?type=follow"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[]'

  Scenario: A public project stays public and followers hear about it
    Given I am "Catrobat"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    And the JSON response field "private" should be 'false'
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/notifications?type=follow"
    Then the response status code should be "200"
    And the client response should contain "created a new game"
