@api @projects
Feature: Example projects follow the visibility rules of the other public project lists

  Background:
    Given there are users:
      | id | name       | is_minor | consent_status | parent_email   |
      | 1  | Catrobat   | false    | not_required   |                |
      | 2  | MinorUser  | true     | granted        | parent@test.at |
      | 3  | MinorOwner | true     | granted        | parent@test.at |
    And there are projects:
      | id | name              | owned by   | visible | auto_hidden | private | has_missing_files | not_for_kids |
      | 1  | visible example   | Catrobat   | true    | false       | false   | false             | 0            |
      | 2  | deleted example   | Catrobat   | false   | false       | false   | false             | 0            |
      | 3  | hidden example    | Catrobat   | true    | true        | false   | false             | 0            |
      | 4  | private example   | Catrobat   | true    | false       | true    | false             | 0            |
      | 5  | no files example  | Catrobat   | true    | false       | false   | true              | 0            |
      | 6  | not for kids      | Catrobat   | true    | false       | false   | false             | 1            |
      | 7  | minor not for kid | MinorOwner | true    | false       | false   | false             | 1            |
    And following projects are examples:
      | name              | active | priority |
      | visible example   | 1      | 7        |
      | deleted example   | 1      | 6        |
      | hidden example    | 1      | 5        |
      | private example   | 1      | 4        |
      | no files example  | 1      | 3        |
      | not for kids      | 1      | 2        |
      | minor not for kid | 1      | 1        |

  Scenario: Guests do not see deleted, hidden, private or file-less example projects
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/?category=example"
    Then the response status code should be "200"
    And the response should contain example projects in the following order:
      | Name              |
      | visible example   |
      | not for kids      |
      | minor not for kid |

  Scenario: Example projects expose the not-for-kids value of their project
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/?category=example&attributes=name,not_for_kids"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"visible example"'
    And the JSON response field "data.0.not_for_kids" should be "0"
    And the JSON response field "data.1.name" should be '"not for kids"'
    And the JSON response field "data.1.not_for_kids" should be "1"

  Scenario: Minors do not see the not-for-kids example projects of others
    Given I use a valid JWT Bearer token for "MinorUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/?category=example"
    Then the response status code should be "200"
    And the response should contain example projects in the following order:
      | Name            |
      | visible example |

  Scenario: Minors still see their own not-for-kids example projects
    Given I use a valid JWT Bearer token for "MinorOwner"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/?category=example"
    Then the response status code should be "200"
    And the response should contain example projects in the following order:
      | Name              |
      | visible example   |
      | minor not for kid |
