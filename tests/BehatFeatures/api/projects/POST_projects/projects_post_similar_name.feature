@api @projects @upload
Feature: An upload only replaces the project with exactly the same name

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |

  Scenario Outline: Names the database compares as equal are still two projects
    Given there are projects:
      | id | name       | owned by | description |
      | 1  | <existing> | Catrobat | keep me     |
    And I have a project with "name" set to "<uploaded>"
    And I am "Catrobat"
    When I upload this generated project
    Then the response status code should be "201"
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/1"
    Then the response status code should be "200"
    And the JSON response field "description" should be '"keep me"'

    Examples:
      | existing | uploaded |
      | Cat 🐶   | Cat 🐱   |
      | Game     | game     |
      | Resume   | Résumé   |

  Scenario: The same name with an emoji is still an update
    Given there are projects:
      | id | name   | owned by |
      | 1  | Cat 🐱 | Catrobat |
      | 2  | Cat 🐶 | Catrobat |
    And I have a project with "name" set to "Cat 🐶"
    And I am "Catrobat"
    When I upload this generated project
    Then the response status code should be "201"
    And the JSON response field "id" should be '"2"'
