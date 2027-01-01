@api @projects @upload
Feature: Followers hear about a new project once, not about every new version of it

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | Fan      |
    And there are followers:
      | name | following |
      | Fan  | Catrobat  |

  Scenario: Uploading a new version of a project does not announce a new game
    Given there are projects:
      | id | name | owned by |
      | 1  | test | Catrobat |
    And I am "Catrobat"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    And the JSON response field "id" should be '"1"'
    Given I use a valid JWT Bearer token for "Fan"
    When I request "GET" "/api/notifications?type=follow"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[]'
