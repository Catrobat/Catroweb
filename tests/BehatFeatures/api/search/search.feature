@api @search
Feature: Search projects and users

  Background:
    Given there are users:
      | name     | id |
      | Catrobat | 1  |
      | User1    | 2  |
      | NewUser  | 3  |
      | Fritz    | 4  |
    And there are projects:
      | id | name             | description | owned by | downloads | views | upload time      | version |
      | 1  | Galaxy War       | p1          | User1    | 3         | 12    | 01.01.2013 12:00 | 0.8.5   |
      | 2  | Minions          |             | Catrobat | 33        | 9     | 01.02.2013 13:00 | 0.8.5   |
      | 3  | Fisch            |             | User1    | 133       | 33    | 01.01.2012 13:00 | 0.8.5   |
      | 4  | Ponny            | p2          | User1    | 245       | 33    | 01.01.2012 13:00 | 0.8.5   |
      | 5  | MarkoTheBest     |             | NewUser  | 335       | 33    | 01.01.2012 13:00 | 0.8.5   |
      | 6  | Whack the Marko  | Universe    | Catrobat | 2         | 33    | 01.02.2012 13:00 | 0.8.5   |
      | 7  | Superponny Fritz | p1 p2 p3    | User1    | 4         | 33    | 01.01.2012 12:00 | 0.8.5   |
      | 8  | Universe         |             | User1    | 23        | 33    | 01.01.2012 13:00 | 0.8.5   |
      | 9  | Webteam          |             | User1    | 100       | 33    | 01.01.2012 13:00 | 0.8.5   |
      | 10 | Fritz the Cat    |             | User1    | 112       | 33    | 01.01.2012 13:00 | 0.8.5   |
    And the current time is "01.08.2014 13:00"
    And the server name is "pocketcode.org"
    And I wait for the search index to be updated

  Scenario: Search for a project without query does not work
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search"
    Then the response code should be "400"

  Scenario: Search for a project / user using the query parameter
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Fritz"
    Then the response code should be "200"
    Then the search response should contain 2 projects
    Then the search response should contain 1 users
    Then the search response should contain the following projects:
      | Name             |
      | Superponny Fritz |
      | Fritz the Cat    |
    And the search response should contain the following users:
      | Name  |
      | Fritz |

  Scenario: Search for a project / user using the query parameter can also have pagination
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Fritz&limit=1&offset=0"
    Then the response code should be "200"
    Then the search response should contain 1 projects
    Then the search response should contain 1 users

  Scenario: Search for a project /user can result in no results
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=NOTHING_TO_FIND"
    Then the response code should be "200"
    Then the search response should contain 0 projects
    Then the search response should contain 0 users

  Scenario: Search only for projects
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Fritz&type=projects"
    Then the response code should be "200"
    Then the search response should not contain any "users"
    Then the search response should contain 2 projects
    Then the search response should contain the following projects:
      | Name             |
      | Superponny Fritz |
      | Fritz the Cat    |

  Scenario: Search only for users
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Fritz&type=users"
    Then the response code should be "200"
    Then the search response should not contain any "projects"
    Then the search response should contain 1 users
    Then the search response should contain the following users:
      | Name  |
      | Fritz |

  Scenario: Search for a invalid type
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Fritz&type=invalid"
    Then the response code should be "400"

  Scenario: Search for studios by name
    Given there are studios:
      | id | name           | description        | allow_comments | is_public |
      | 1  | Art Studio     | Creative art space | true           | true      |
      | 2  | Game Makers    | Building games     | true           | true      |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I wait for the search index to be updated
    And I request "GET" "/api/search?query=Art+Studio&type=studios"
    Then the response code should be "200"
    Then the search response should contain 1 studios
    Then the search response should contain the following studios:
      | Name       |
      | Art Studio |

  Scenario: Search for studios included in default search results
    Given there are studios:
      | id | name        | description    | allow_comments | is_public |
      | 1  | Game Makers | Building games | true           | true      |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I wait for the search index to be updated
    And I request "GET" "/api/search?query=Game+Makers"
    Then the response code should be "200"
    Then the search response should contain the following studios:
      | Name        |
      | Game Makers |

  Scenario: Projects, users and studios named after an English stop word can be found
    Given there are users:
      | name | id |
      | Will | 5  |
    And there are projects:
      | id | name     | description | owned by | downloads | views | upload time      | version |
      | 11 | Will     |             | Fritz    | 3         | 12    | 01.01.2013 12:00 | 0.8.5   |
      | 12 | The Will |             | Fritz    | 3         | 12    | 01.01.2013 12:00 | 0.8.5   |
    And there are studios:
      | id | name | description    | allow_comments | is_public |
      | 1  | Will | Building games | true           | true      |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I wait for the search index to be updated
    And I request "GET" "/api/search?query=Will"
    Then the response code should be "200"
    And the search response should contain 2 projects
    And the search response should contain the following projects:
      | Name     |
      | Will     |
      | The Will |
    And the search response should contain 1 users
    And the search response should contain the following users:
      | Name |
      | Will |
    And the search response should contain 1 studios
    And the search response should contain the following studios:
      | Name |
      | Will |
    When I request "GET" "/api/search?query=The+Will&type=projects"
    Then the response code should be "200"
    And the search response should contain 1 projects
    And the search response should contain the following projects:
      | Name     |
      | The Will |

  Scenario: A cursor beyond Elasticsearch's result window returns an empty page instead of an error
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Fritz&cursor=MTAwMDA%3D"
    Then the response code should be "200"
    Then the search response should contain 0 projects
    Then the search response should contain 0 users

  Scenario: A cursor whose page would cross the result window still answers
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Fritz&limit=20&cursor=OTk5NQ%3D%3D"
    Then the response code should be "200"
    Then the search response should contain 0 projects
    Then the search response should contain 0 users

  # "there are Scratch projects" seeds what the fake Scratch search API (FakeScratchSearch) finds.
  Scenario: Scratch's search results leave out projects already imported to Share
    Given there are Scratch projects:
      | id       | name             | username    | imported as |
      | 70058680 | Fritz goes Pong  | scratchcat  |             |
      | 70058681 | Space Race       | fritzfan    |             |
      | 70058682 | Fritz imported   | someone     | 3           |
      | 70058683 | Something else   | nobody      |             |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Fritz&type=scratch"
    Then the response code should be "200"
    And the search response should contain 2 scratch_projects
    And the client response should contain "70058680"
    And the client response should contain "70058681"
    And the client response should not contain "70058682"
    And the client response should not contain "70058683"
    And the search response should not contain any "projects"

  Scenario: A Scratch project drops out of the Scratch results once it was imported
    Given there are Scratch projects:
      | id       | name            | username   |
      | 70058680 | Gamma Ray Racer | scratchcat |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Gamma&type=scratch"
    Then the search response should contain 1 scratch_projects
    When I request "POST" "/api/projects/scratch/70058680"
    And I request "GET" "/api/search?query=Gamma&type=scratch"
    Then the response code should be "200"
    And the search response should contain 0 scratch_projects

  # Scratch's live search is slow, so the default search leaves it out; the search page asks for it in parallel.
  Scenario: Scratch projects are not part of the default search results
    Given there are Scratch projects:
      | id       | name            | username   |
      | 70058680 | Fritz goes Pong | scratchcat |
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/search?query=Pong"
    Then the response code should be "200"
    And the search response should contain 0 scratch_projects
    And the client response should not contain "Fritz goes Pong"
