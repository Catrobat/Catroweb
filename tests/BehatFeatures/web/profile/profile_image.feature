@web @profile_page
Feature:
  In order to manage the my profile page
  As a logged in user
  I want to be able to change my password, email, and upload an avatar image and delete my own programs

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for AJAX to finish
    Then I should see "Profile"

  Scenario: the change picture control is a keyboard-operable button
    Then the element "button.profile__basic-info__avatar__btn-change[type='button'][aria-label]" should exist

  Scenario: uploading avatar should work
    When I attach the avatar "logo.png" to "own-profile-picture-upload-field"
    And I wait for AJAX to finish
    And I wait for the element "#share-snackbar-label" to contain "Your image was uploaded successfully!"
    Then the avatar img tag should not have the "default" data url

  Scenario: upload corrupt image as profile picture
    When I attach the avatar "corrupt.jpg" to "own-profile-picture-upload-field"
    And I wait for AJAX to finish
    Then I wait for the element "#share-snackbar-label" to contain "Profile picture invalid or not supported"
    Then the avatar img tag should have the "default" data url
