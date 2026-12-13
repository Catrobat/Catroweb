Feature: Images of hidden and deleted projects are not public

  Background:
    Given there are users:
      | id | name  |
      | 1  | Owner |
      | 2  | Other |
    And there are admins:
      | name  |
      | Admin |
    And there are projects:
      | id | name     | owned by |
      | 1  | project1 | Owner    |
    And project "1" has a screenshot

  Scenario Outline: Guests don't get the images of a project hidden by moderation
    Given the project "project1" is auto-hidden
    Then the images of project "1" should not be in the public folders
    When I request "GET" "/project-files/1/images/<image>"
    Then the response status code should be "404"

    Examples:
      | image                              |
      | screenshots/screen_1.png           |
      | screenshots/screen_1-card@1x.webp  |
      | thumbnails/screen_1.png            |

  Scenario Outline: Guests don't get the images of a deleted project
    Given project "project1" is not visible
    Then the images of project "1" should not be in the public folders
    When I request "GET" "/project-files/1/images/<image>"
    Then the response status code should be "404"

    Examples:
      | image                              |
      | screenshots/screen_1.png           |
      | screenshots/screen_1-card@1x.webp  |
      | thumbnails/screen_1.png            |

  Scenario Outline: The owner and admins still see the images of a project hidden by moderation
    Given the project "project1" is auto-hidden
    And I use a valid JWT Bearer token for "<viewer>"
    When I request "GET" "/project-files/1/images/<image>"
    Then the response status code should be "200"
    And the response Header should contain the key "Cache-Control" with the value 'no-store, private'

    Examples:
      | viewer | image                             |
      | Owner  | screenshots/screen_1.png          |
      | Owner  | screenshots/screen_1-card@1x.webp |
      | Owner  | thumbnails/screen_1.png           |
      | Admin  | screenshots/screen_1.png          |
      | Admin  | thumbnails/screen_1.png           |

  Scenario Outline: Other users don't see them, and the owner gets only images of this project
    Given the project "project1" is auto-hidden
    And I use a valid JWT Bearer token for "<viewer>"
    When I request "GET" "/project-files/1/images/<image>"
    Then the response status code should be "404"

    Examples:
      | viewer | image                    |
      | Other  | screenshots/screen_1.png |
      | Other  | thumbnails/screen_1.png  |
      | Owner  | screenshots/screen_2.png |

  Scenario: The links to the images of a hidden project lead to the authorized route
    Given there are projects:
      | id | name     | owned by |
      | 2  | original | Other    |
    And there are forward remix relations:
      | ancestor_id | descendant_id | depth |
      | 2           | 2             | 0     |
      | 2           | 1             | 1     |
      | 1           | 1             | 0     |
    And the project "project1" is auto-hidden
    And I use a valid JWT Bearer token for "Owner"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/2/remix-graph"
    Then the response status code should be "200"
    And the client response should contain "project-files"
    And the client response should contain "screen_1.png"

  Scenario Outline: After the owner deletes a project, only the owner and admins see its images
    Given I use a valid JWT Bearer token for "Owner"
    When I request "DELETE" "/api/projects/1"
    Then the response status code should be "204"
    And the images of project "1" should not be in the public folders
    Given I use a valid JWT Bearer token for "<viewer>"
    When I request "GET" "/project-files/1/images/screenshots/screen_1.png"
    Then the response status code should be "<status>"

    Examples:
      | viewer | status |
      | Owner  | 200    |
      | Admin  | 200    |
      | Other  | 404    |

  Scenario: Deleting an account deletes the images of its projects
    Given I use a valid JWT Bearer token for "Owner"
    When I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    And the images of project "1" should not be in the public folders

  Scenario: Restoring a project brings its images back
    Given the project "project1" is auto-hidden
    And the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "Owner"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "Wrongly hidden"}
      """
    When I request "POST" "/api/projects/1/appeal"
    Then the response status code should be "201"
    And the images of project "1" should not be in the public folders
    Given I use a valid JWT Bearer token for "Admin"
    And I have the following JSON request body:
      """
      {"action": "approve"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"
    And the images of project "1" should be in the public folders
