const loginForm = document.getElementById("loginForm");

loginForm.addEventListener("submit", async (event) => {
  event.preventDefault();

  const email = document.getElementById("email").value.trim();
  const password = document.getElementById("password").value;
  const errorMessage = document.getElementById("errorMessage");
  const loginButton = document.getElementById("loginButton");

  errorMessage.textContent = "";
  loginButton.disabled = true;
  loginButton.textContent = "Logging in...";

  try {
    const response = await fetch("backend/auth/login.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      credentials: "same-origin",
      body: JSON.stringify({ email, password })
    });

    const data = await response.json();

    if (!response.ok || !data.success) {
      throw new Error(data.message || "Login failed.");
    }

    // The server chooses the redirect based on the verified database role.
    window.location.assign(data.redirect);
  } catch (error) {
    errorMessage.textContent =
      error.message || "Unable to connect. Please try again.";
  } finally {
    loginButton.disabled = false;
    loginButton.textContent = "Login";
  }
});
