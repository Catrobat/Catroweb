@api @projects
Feature: The extension should be used in addition to the flavor to find projects in the homepage categories

  Background:
    Given there are users:
      | id | name     | password |
      | 1  | Catrobat | 123456   |
      | 2  | User1    | 123456   |
      | 3  | User2    | 123456   |
      | 4  | User3    | 123456   |
    And there are extensions:
      | id | internal_title |
      | 1  | embroidery     |
      | 2  | arduino        |
    And there are flavors:
      | id | name       |
      | 1  | pocketcode |
      | 2  | luna       |
      | 3  | embroidery |
    And there are projects:
      | id | name      | extensions         | flavor     | views | downloads | upload time |
      | 1  | project 1 | embroidery         | pocketcode | 5     | 5         | -1 hour     |
      | 2  | project 2 | embroidery,arduino | embroidery | 4     | 4         | -2 hours    |
      | 3  | project 3 |                    | pocketcode | 3     | 3         | -3 hours    |
      | 4  | project 4 |                    | embroidery | 2     | 2         | -4 hours    |
      | 5  | project 5 |                    | luna       | 1     | 1         | -5 hours    |

  Scenario: Get recent projects
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/?category=recent&flavor=embroidery"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then the response should contain projects in the following order:
      | Name      |
      | project 1 |
      | project 2 |
      | project 4 |

  Scenario: Get recent projects
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/?category=most_downloaded&flavor=embroidery"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then the response should contain projects in the following order:
      | Name      |
      | project 1 |
      | project 2 |
      | project 4 |

  Scenario: Get recent projects
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/?category=most_viewed&flavor=embroidery"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then the response should contain projects in the following order:
      | Name      |
      | project 1 |
      | project 2 |
      | project 4 |

  Scenario Outline: A project with several extensions does not end the list early
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects?category=<category>&flavor=embroidery&limit=2"
    Then the response status code should be "200"
    And the response should contain projects in the following order:
      | Name      |
      | project 1 |
      | project 2 |
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects?category=<category>&flavor=embroidery&limit=2"
    Then the response status code should be "200"
    And the response should contain projects in the following order:
      | Name      |
      | project 4 |
    And the JSON response field "has_more" should be "false"

    Examples:
      | category        |
      | recent          |
      | most_viewed     |
      | most_downloaded |
      | trending        |
