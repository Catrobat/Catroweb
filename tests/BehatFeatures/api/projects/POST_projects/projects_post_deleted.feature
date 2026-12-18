@api @projects @upload
Feature: Uploading a project again after deleting it publishes it again

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |

  Scenario: The upload creates a new, public project instead of updating the deleted one
    Given there are projects:
      | id | name | owned by | visible |
      | 1  | test | Catrobat | false   |
    And I am "Catrobat"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    And the uploaded project should exist in the database
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/?category=recent"
    Then the response status code should be "200"
    And the client response should contain "test"

  Scenario: The next upload updates the new project, not the deleted one
    Given there are projects:
      | id | name | owned by | visible |
      | 1  | test | Catrobat | false   |
      | 2  | test | Catrobat | true    |
    And I am "Catrobat"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    And the JSON response field "id" should be '"2"'

  Scenario: Deleting and uploading again does not bring back a project hidden by moderation
    Given there are projects:
      | id | name | owned by | visible | auto_hidden |
      | 1  | test | Catrobat | false   | true        |
    And I am "Catrobat"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    And the JSON response field "id" should be '"1"'
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/?category=recent"
    Then the response status code should be "200"
    And the client response should not contain "test"

  Scenario: A public project with a similar name is not replaced
    Given there are projects:
      | id | name | owned by | visible |
      | 1  | TEST | Catrobat | true    |
      | 2  | test | Catrobat | false   |
    And I am "Catrobat"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/1"
    Then the response status code should be "200"
    And the JSON response field "name" should be '"TEST"'

  Scenario: A project hidden by moderation does not hide an upload with a similar name
    Given there are projects:
      | id | name | owned by | visible | auto_hidden |
      | 1  | TEST | Catrobat | false   | true        |
    And I am "Catrobat"
    When I upload a valid Catrobat project
    Then the response status code should be "201"
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/?category=recent"
    Then the response status code should be "200"
    And the client response should contain "test"
