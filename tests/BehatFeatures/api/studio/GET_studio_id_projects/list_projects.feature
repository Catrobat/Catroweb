@api @studio
Feature: List studio projects

  Background:
    Given there are users:
      | id | name       |
      | 1  | Admin      |
      | 2  | Non-member |
    And there are projects:
      | id | name     | owned by |
      | 1  | Project1 | Admin    |
      | 2  | Project2 | Admin    |
    And there are studios:
      | id | name           | description     | is_public |
      | 1  | Studio1        | Test studio     | true      |
      | 2  | PrivateStudio  | Private studio  | false     |
    And there are studio users:
      | id | user  | studio_name   | role  |
      | 1  | Admin | Studio1       | admin |
      | 2  | Admin | PrivateStudio | admin |
    And there are studio projects:
      | user  | studio_name | project_name |
      | Admin | Studio1     | Project1     |
      | Admin | Studio1     | Project2     |

  Scenario: List projects in a studio
    When I GET "/api/studios/1/projects"
    Then the response status code should be "200"
    And the client response should contain "Project1"
    And the client response should contain "Project2"
    And the client response should contain "has_more"

  Scenario: List projects of non-existent studio returns 404
    When I GET "/api/studios/nonexistent/projects"
    Then the response status code should be "404"

  Scenario: List projects with limit
    When I GET "/api/studios/1/projects?limit=1"
    Then the response status code should be "200"
    And the client response should contain "has_more"

  Scenario: Response contains project details
    When I GET "/api/studios/1/projects"
    Then the response status code should be "200"
    And the client response should contain "added_by"
    And the client response should contain "added_at"

  Scenario: A project shows when it was uploaded, not when it was added to the studio
    Given the current time is "03.07.2012 12:00"
    And there are projects:
      | id | name       | owned by | upload time      |
      | 3  | OldProject | Admin    | 01.07.2012 12:00 |
    And there are studios:
      | id | name    | description  | is_public |
      | 3  | Studio3 | Other studio | true      |
    And there are studio users:
      | id | user  | studio_name | role  |
      | 3  | Admin | Studio3     | admin |
    And there are studio projects:
      | user  | studio_name | project_name |
      | Admin | Studio3     | OldProject   |
    When I GET "/api/studios/3/projects"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"OldProject"'
    And the JSON response field "data.0.uploaded_string" should be '"2 days ago"'

  Scenario: Invalid cursor returns 400
    When I GET "/api/studios/1/projects?cursor=invalid!!"
    Then the response status code should be "400"

  Scenario: Non-member cannot list projects of a private studio
    Given I use a valid JWT Bearer token for "Non-member"
    When I GET "/api/studios/2/projects"
    Then the response status code should be "403"

  Scenario: Unauthenticated user cannot list projects of a private studio
    When I GET "/api/studios/2/projects"
    Then the response status code should be "403"

  Scenario: Member of private studio can list projects
    Given I use a valid JWT Bearer token for "Admin"
    When I GET "/api/studios/2/projects"
    Then the response status code should be "200"

  Scenario: Paging follows creation date, then id, without missing or duplicating projects
    Given there are projects:
      | id | name     | owned by |
      | 3  | ProjectA | Admin    |
      | 4  | ProjectB | Admin    |
      | 5  | ProjectC | Admin    |
      | 6  | ProjectD | Admin    |
      | 7  | ProjectE | Admin    |
    And there are studios:
      | id | name        | description  | is_public |
      | 4  | PagedStudio | Paged studio | true      |
    And there are studio users:
      | id | user  | studio_name | role  |
      | 4  | Admin | PagedStudio | admin |
    And there are studio projects:
      | user  | studio_name | project_name | created_on          |
      | Admin | PagedStudio | ProjectA     | 2026-01-03 12:00:00 |
      | Admin | PagedStudio | ProjectB     | 2026-01-02 12:00:00 |
      | Admin | PagedStudio | ProjectC     | 2026-01-02 12:00:00 |
      | Admin | PagedStudio | ProjectD     | 2026-01-01 12:00:00 |
      | Admin | PagedStudio | ProjectE     | 2026-01-02 12:00:00 |
    When I request every page of "/api/studios/4/projects?limit=2"
    Then the pages should list these items in order:
      | id | name     |
      | 3  | ProjectA |
      | 7  | ProjectE |
      | 5  | ProjectC |
      | 4  | ProjectB |
      | 6  | ProjectD |
    And the JSON response field "has_more" should be "false"
    And the JSON response should not have field "next_cursor"

  Scenario: Paging continues after the last project of a page was removed
    Given there are projects:
      | id | name   | owned by |
      | 3  | Newest | Admin    |
      | 4  | Middle | Admin    |
      | 5  | Oldest | Admin    |
    And there are studios:
      | id | name        | description  | is_public |
      | 4  | PagedStudio | Paged studio | true      |
    And there are studio users:
      | id | user  | studio_name | role  |
      | 4  | Admin | PagedStudio | admin |
    And there are studio projects:
      | user  | studio_name | project_name | created_on          |
      | Admin | PagedStudio | Newest       | 2026-01-03 12:00:00 |
      | Admin | PagedStudio | Middle       | 2026-01-02 12:00:00 |
      | Admin | PagedStudio | Oldest       | 2026-01-01 12:00:00 |
    And I use a valid JWT Bearer token for "Admin"
    When I GET "/api/studios/4/projects?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"Newest"'
    And the JSON response field "data.1.name" should be '"Middle"'
    And the JSON response field "has_more" should be "true"
    And I save the next_cursor from the response
    When I DELETE "/api/studios/4/projects/4"
    Then the response status code should be "204"
    When I request page 2 with the saved cursor at "/api/studios/4/projects?limit=2"
    Then the response status code should be "200"
    And the JSON response field "data.0.name" should be '"Oldest"'
    And the JSON response field "has_more" should be "false"
    And the JSON response should not have field "next_cursor"
    And the client response should not contain "Newest"
    And the client response should not contain "Middle"

  Scenario: Empty studio returns an empty project list with no next page
    Given there are studios:
      | id | name        | description  | is_public |
      | 4  | EmptyStudio | Empty studio | true      |
    And there are studio users:
      | id | user  | studio_name | role  |
      | 4  | Admin | EmptyStudio | admin |
    When I GET "/api/studios/4/projects"
    Then the response status code should be "200"
    And the JSON response field "data" should be "[]"
    And the JSON response field "has_more" should be "false"
    And the JSON response should not have field "next_cursor"
