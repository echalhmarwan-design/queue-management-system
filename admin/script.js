
// ==============================
// 1. Dashboard Statistics
// ==============================

let totalVisitors = 150;
let activeAgents = 2;
let waitingTickets = 12;
let availableCounters = 4;


// ==============================
// 2. Agents Data
// ==============================

let agents = [
    {
        id: 1,
        name: "Ahmed",
        email: "ahmed@gmail.com",
        status: "Active"
    },
    {
        id: 2,
        name: "Youssef",
        email: "youssef@gmail.com",
        status: "Active"
    }
];


// ==============================
// 3. Display Agents
// ==============================

function displayAgents() {

    let agentsList = document.getElementById("agentsList");

    agentsList.innerHTML = "";

    agents.forEach(function(agent) {

        agentsList.innerHTML += `
            <tr>
                <td>${agent.id}</td>
                <td>${agent.name}</td>
                <td>${agent.email}</td>
                <td class="status">${agent.status}</td>
                <td>
                    <button
                        class="delete-btn"
                        onclick="deleteAgent(${agent.id})">
                        Delete
                    </button>
                </td>
            </tr>
        `;

    });

    // Update active agents counter
    activeAgents = agents.filter(function(agent) {
        return agent.status === "Active";
    }).length;

    document.getElementById("activeAgents").textContent = activeAgents;
}


// ==============================
// 4. Add New Agent
// ==============================

let agentForm = document.getElementById("agentForm");

agentForm.addEventListener("submit", function(event) {

    event.preventDefault();

    let name = document.getElementById("agentName").value.trim();
    let email = document.getElementById("agentEmail").value.trim();

    if (name === "" || email === "") {
        alert("Please fill in all fields!");
        return;
    }

    let newAgent = {
        id: agents.length > 0
            ? Math.max(...agents.map(agent => agent.id)) + 1
            : 1,
        name: name,
        email: email,
        status: "Active"
    };

    agents.push(newAgent);

    displayAgents();

    agentForm.reset();

});


// ==============================
// 5. Delete Agent
// ==============================

function deleteAgent(id) {

    let confirmation = confirm("Are you sure you want to delete this agent?");

    if (confirmation) {

        agents = agents.filter(function(agent) {
            return agent.id !== id;
        });

        displayAgents();

    }

}


// ==============================
// 6. Initialize Dashboard
// ==============================

displayAgents();
