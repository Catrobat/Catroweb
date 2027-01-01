@api
Feature: GET /api/featured-banners skips banners linking to studios that are hidden or disabled

  Background:
    Given there are studios:
      | id | name           | auto_hidden | is_enabled |
      | 1  | VisibleStudio  | false       | true       |
      | 2  | HiddenStudio   | true        | true       |
      | 3  | DisabledStudio | false       | false      |
    And there are featured banners:
      | title           | active | priority | type   | studio_id | url                   |
      | Visible banner  | 1      | 4        | studio | 1         |                       |
      | Hidden banner   | 1      | 3        | studio | 2         |                       |
      | Disabled banner | 1      | 2        | studio | 3         |                       |
      | Link banner     | 1      | 1        | link   |           | https://example.test/ |

  Scenario: Banners of hidden and disabled studios are not returned, banners without a studio are
    When I request "GET" "/api/featured-banners"
    Then the response status code should be "200"
    And the client response should contain "Visible banner"
    And the client response should contain "Link banner"
    And the client response should not contain "Hidden banner"
    And the client response should not contain "Disabled banner"
