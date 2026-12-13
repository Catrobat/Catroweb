@api @studio
Feature: Studio member actions reveal nothing about the target to non-admins

  Background:
    Given there are users:
      | id | name         |
      | 1  | StudioAdmin  |
      | 2  | Member       |
      | 3  | BannedMember |
      | 4  | Outsider     |
    And there are studios:
      | id | name          | is_public |
      | 1  | Closed Studio | false     |
    And there are studio users:
      | id | user         | studio_id | role   | status |
      | 1  | StudioAdmin  | 1         | admin  | active |
      | 2  | Member       | 1         | member | active |
      | 3  | BannedMember | 1         | member | banned |

  Scenario Outline: A non-admin gets the same response for every target
    Given I use a valid JWT Bearer token for "<caller>"
    When I POST "/api/studios/1/members/1/<action>"
    Then the response status code should be "403"
    When I POST "/api/studios/1/members/2/<action>"
    Then the response status code should be "403"
    When I POST "/api/studios/1/members/3/<action>"
    Then the response status code should be "403"
    When I POST "/api/studios/1/members/4/<action>"
    Then the response status code should be "403"
    When I POST "/api/studios/1/members/nonexistent/<action>"
    Then the response status code should be "403"

    Examples:
      | caller       | action  |
      | Member       | promote |
      | Member       | demote  |
      | Member       | ban     |
      | BannedMember | promote |
      | BannedMember | demote  |
      | BannedMember | ban     |
      | Outsider     | promote |
      | Outsider     | demote  |
      | Outsider     | ban     |
