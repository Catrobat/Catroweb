@api @projects
Feature: Get project

  Background:
    Given there are users:
      | id | name     | password |
      | 1  | Catrobat | 123456   |
      | 2  | User1    | 123456   |
    And there are projects:
      | id | name      | owned by | views | upload time      | FileSize | version | flavor     | private | visible |
      | 1  | project 1 | Catrobat | 10    | 01.08.2014 12:00 | 1048576  | 0.8.5   | pocketcode | false   | true    |
      | 2  | project 2 | User1    | 50    | 02.08.2014 12:00 | 1048576  | 0.8.5   | luna       | false   | true    |
      | 3  | project 3 | Catrobat | 40    | 03.08.2014 12:00 | 1048576  | 0.8.5   | pocketcode | true    | true    |
      | 4  | project 4 | Catrobat | 40    | 03.08.2014 12:00 | 1048576  | 0.8.5   | pocketcode | true    | false   |

  Scenario: Get specific project
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/1"
    Then the response status code should be "200"
    Then the response should have the project model structure
    Then the response should contain the following project:
      | Name      |
      | project 1 |


  Scenario: Get specific project
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/2"
    Then the response status code should be "200"
    Then the response should have the project model structure
    Then the response should contain the following project:
      | Name      |
      | project 2 |

  Scenario: Accessing private project must be possible
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/3"
    Then the response status code should be "200"
    Then the response should have the project model structure
    Then the response should contain the following project:
      | Name      |
      | project 3 |

  Scenario: Accessing hidden project must be not possible
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/4"
    Then the response status code should be "404"
    Then the response content must be empty

  Scenario: Get specific project with no existing id
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/5"
    Then the response status code should be "404"
    Then the response content must be empty

  Scenario: Get specific project without accept header
    Given I have a request header "HTTP_ACCEPT" with value "invalid"
    And I request "GET" "/api/projects/1"
    Then the response status code should be "406"

  Scenario Outline: A project hidden by moderation is open to its owner and admins, as it is on the project page
    Given there are admins:
      | name  |
      | Admin |
    And the project "project 1" is auto-hidden
    And I use a valid JWT Bearer token for "<viewer>"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/1"
    Then the response status code should be "<status>"

    Examples:
      | viewer   | status |
      | Catrobat | 200    |
      | Admin    | 200    |
      | User1    | 404    |

  Scenario Outline: Tags and extensions are named in the visitor's language
    Given there are tags:
      | internal_title | title_ltm_code      |
      | game           | tags.tag.game.title |
    And there are extensions:
      | internal_title | title_ltm_code                   |
      | drone          | extensions.extension.drone.title |
    And there are projects:
      | id | name      | owned by | tags | extensions |
      | 10 | project10 | Catrobat | game | drone      |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "HTTP_ACCEPT_LANGUAGE" with value "<language>"
    When I request "GET" "/api/projects/10"
    Then the response status code should be "200"
    And the JSON response field "tags.game" should be '"<tag>"'
    And the JSON response field "extensions.drone" should be '"<extension>"'

    Examples:
      | language | tag   | extension |
      | de-DE    | Spiel | Drohne    |
      | en       | Game  | Drone     |
