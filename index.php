<?php
// index.php - REAL-TIME Paddy Disease & Pest Classifier (Improved rejection logic to reduce false negatives)
if (isset($_POST['imageBase64'])) {
    $img = $_POST['imageBase64'];
    $img = preg_replace('#^data:image/\w+;base64,#i', '', $img);
    $img = str_replace(' ', '+', $img);
    $data = base64_decode($img);

    if (!is_dir('uploads')) mkdir('uploads', 0777, true);
    $fileName = 'uploads/' . uniqid() . '.png';
    file_put_contents($fileName, $data);

    echo json_encode(['status' => 'success', 'file' => $fileName]);
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#3c78e0">

<!-- Pin tfjs version for offline caching -->
<script src="https://cdn.jsdelivr.net/npm/@tensorflow/tfjs@4.20.0/dist/tf.min.js"></script>

<script>
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('sw.js')
        .then(reg => console.log('Service Worker registered'))
        .catch(err => console.log('Service Worker error: ', err));
    });
  }
</script>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Paddy Disease & Pest Classifier • Real-Time</title>
<script src="https://cdn.jsdelivr.net/npm/@tensorflow/tfjs@latest"></script>
<style>
    @import url('https://fonts.googleapis.com/css2?family=Google+Sans:wght@400;500;700&display=swap');
    body { font-family: 'Google Sans', Arial, sans-serif; background: #f8f9fa; margin:0; padding:20px; color:#202124; }
    header { text-align:center; margin-bottom:30px; }
    .tm-logo { display:inline-block; background:#3c78e0; color:white; padding:6px 16px; border-radius:30px; font-size:15px; font-weight:700; }
    h1 { font-size:32px; font-weight:500; color:#3c78e0; margin:10px 0 0; }
    .main { display:flex; justify-content:center; gap:40px; flex-wrap:wrap; }
    .card { background:white; border-radius:16px; box-shadow:0 8px 30px rgba(0,0,0,0.1); width:460px; overflow:hidden; }
    .preview-area { height:320px; background:#111; position:relative; overflow:hidden; }
    video, img, canvas { width:100%; height:100%; object-fit:cover; object-position:center; display:block; }
    .live-dot { position:absolute; top:16px; right:16px; width:14px; height:14px; background:#4caf50; border-radius:50%; box-shadow:0 0 12px #4caf50; animation:pulse 2s infinite; z-index:10; }
    @keyframes pulse { 0%,100% { opacity:0.4; } 50% { opacity:1; } }
    .controls { padding:16px; display:flex; gap:12px; background:#f1f3f4; }
    button { flex:1; padding:14px; font-size:16px; font-weight:500; border:none; border-radius:8px; cursor:pointer; background:#3c78e0; color:white; }
    button:hover { background:#3367d6; }
    .results { padding:24px; background:#f8f9fa; }
    .results h3 { margin:0 0 20px; font-size:20px; color:#3c78e0; }
    .bar-row { display:flex; align-items:center; margin-bottom:14px; font-size:15px; }
    .class-name { width:190px; font-weight:500; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .bar-container { flex:1; height:28px; background:#e8eaed; border-radius:999px; overflow:hidden; margin:0 14px; }
    .bar { height:100%; border-radius:999px; transition:width 0.3s ease; }
    .percent { width:60px; text-align:right; font-weight:500; color:#5f6368; }
    .top-prediction { margin-top:20px; padding:18px; background:white; border:3px solid #3c78e0; border-radius:12px; font-size:22px; font-weight:500; }
    .details { margin-top:20px; padding:18px; background:#f1f3f4; border-radius:12px; text-align:left; font-size:14.5px; line-height:1.6; }
    .details h4 { margin:0 0 12px; color:#3c78e0; font-size:18px; }
    .details p { margin:8px 0; }
    .details strong { color:#333; }
    .warning-banner { padding:16px; background:#fff3cd; border-left:5px solid #ffc107; color:#856404; margin-bottom:20px; border-radius:8px; font-size:15px; }
    .rejection-message { padding:20px; text-align:center; color:#c62828; font-weight:500; line-height:1.6; background:#ffebee; border-radius:12px; }
</style>
</head>
<body>

<header>
    <div class="tm-logo">REAL-TIME</div>
    <h1>Paddy Disease & Pest Classifier</h1>
</header>

<div class="main">

  <div class="card">
    <div class="preview-area">
        <video id="webcam" autoplay playsinline></video>
        <canvas id="canvas" width="224" height="224" style="display:none;"></canvas>
        <div class="live-dot"></div>
    </div>
    <div class="controls">
        <button id="liveToggle">Start Live Prediction</button>
    </div>
    <div class="results">
        <h3>Real-Time Prediction</h3>
        <div id="liveBars"></div>
        <div id="liveWarning"></div>
        <div id="liveTop" class="top-prediction"></div>
        <div id="liveDetails" class="details"></div>
    </div>
  </div>

  <div class="card">
    <div class="preview-area">
        <img id="uploadedPreview" style="display:none;">
        <div id="uploadPlaceholder" style="color:#9aa0a6; font-size:15px;">Choose image to analyze</div>
    </div>
    <div class="controls">
        <input type="file" id="uploadInput" accept="image/*" style="display:none;">
        <button onclick="document.getElementById('uploadInput').click()">Choose Image</button>
        <button id="predictUpload">Predict</button>
    </div>
    <div class="results" id="uploadResults" style="display:none;">
        <h3>Prediction Result</h3>
        <div id="uploadBars"></div>
        <div id="uploadWarning"></div>
        <div id="uploadTop" class="top-prediction" style="display:none;"></div>
        <div id="uploadDetails" class="details" style="display:none;"></div>
    </div>
  </div>

</div>

<script>
// ====================== CLASSES & INFO (24 classes) ======================
let model, modelReady = false;
const classes = [
    "Bacterial Leaf Blight", "Bacterial Leaf Streak", "Bakanae", "Brown Planthopper",
    "Brown Spot", "Bug", "Grassy Stunt Virus", "Green Leafhopper",
    "Healthy Rice Plant", "Leaf Folders", "Narrow Brown Spot", "Planthopper",
    "Ragged Stunt Virus", "Rice Bug", "Rice Leaf Roller", "Rice Stem Borer",
    "Rice Blast", "Rice False Smut", "Sheath Blight", "Sheath Rot",
    "Stem Rot", "Tungro Virus", "Whorl Maggots", "Not Rice or Pest"
];

const diseaseInfo = [
    {name:"Bacterial Leaf Blight", type:"Bacterial", symptoms:"Long water-soaked lesions turning gray-white with wavy margins", cause:"Xanthomonas oryzae pv. oryzae", prevention:"Plant resistant varieties, balanced nitrogen, good drainage, remove stubble/weeds", treatment:"No cure once infected; focus on prevention"},
    {name:"Bacterial Leaf Streak", type:"Bacterial", symptoms:"Thin dark-green to yellow-brown streaks between veins", cause:"Xanthomonas oryzae pv. oryzicola", prevention:"Resistant varieties, hot water seed treatment, good drainage", treatment:"Cultural control is primary"},
    {name:"Bakanae", type:"Fungal", symptoms:"Elongated thin pale-green seedlings, foot rot, white powdery growth", cause:"Fusarium fujikuroi", prevention:"Hot water seed treatment (53–54°C), fungicide seed soak", treatment:"Seed treatment with fungicides"},
    {name:"Brown Planthopper", type:"Pest", symptoms:"Severe hopperburn, wilting, virus transmission", cause:"Nilaparvata lugens", prevention:"Resistant varieties, timely planting", treatment:"Insecticides when needed"},
    {name:"Brown Spot", type:"Fungal", symptoms:"Small oval brown spots on leaves and grains", cause:"Cochliobolus miyabeanus", prevention:"Balanced NPK + silicon, resistant varieties, hot water seed treatment", treatment:"Fungicide seed treatment"},
    {name:"Bug", type:"Pest", symptoms:"General sucking damage on leaves/grains", cause:"Various hemipteran bugs", prevention:"Regular scouting", treatment:"Targeted insecticides"},
    {name:"Grassy Stunt Virus", type:"Viral", symptoms:"Stunted grassy appearance, excessive tillering, small leaves", cause:"Rice grassy stunt virus (transmitted by brown planthopper)", prevention:"Resistant varieties, control vector BPH", treatment:"No cure; vector control"},
    {name:"Green Leafhopper", type:"Pest", symptoms:"Yellowing leaves, transmits tungro", cause:"Nephotettix virescens", prevention:"Resistant varieties, insecticides if needed", treatment:"Insecticides, biological agents"},
    {name:"Healthy Rice Plant", type:"Healthy", symptoms:"Vibrant green leaves, no lesions or damage", cause:"-", prevention:"Balanced fertilization, proper water management, regular scouting", treatment:"Continue good practices"},
    {name:"Leaf Folders", type:"Pest", symptoms:"Folded and damaged leaves", cause:"Cnaphalocrocis medinalis / Marasmia spp.", prevention:"Avoid excess nitrogen", treatment:"Insecticides"},
    {name:"Narrow Brown Spot", type:"Fungal", symptoms:"Narrow reddish-brown lesions parallel to veins", cause:"Cercospora janseana", prevention:"Balanced nutrients, resistant varieties", treatment:"Fungicides when severe"},
    {name:"Planthopper", type:"Pest", symptoms:"Hopperburn, virus transmission", cause:"Sogatella furcifera", prevention:"Resistant varieties, timely planting", treatment:"Insecticides"},
    {name:"Ragged Stunt Virus", type:"Viral", symptoms:"Stunted plants, ragged leaves, vein swellings", cause:"Rice ragged stunt virus (transmitted by planthopper)", prevention:"Control vector, resistant varieties", treatment:"No cure"},
    {name:"Rice Bug", type:"Pest", symptoms:"Pecky grains, spotted kernels", cause:"Leptocorisa acuta", prevention:"Weed control around field", treatment:"Insecticides at flowering"},
    {name:"Rice Leaf Roller", type:"Pest", symptoms:"Leaves rolled and webbed", cause:"Cnaphalocrocis medinalis", prevention:"Pheromone traps, neem oil", treatment:"Insecticides"},
    {name:"Rice Stem Borer", type:"Pest", symptoms:"Dead heart, whitehead", cause:"Scirpophaga incertulas", prevention:"Synchronous planting, light traps", treatment:"Insecticides when threshold reached"},
    {name:"Rice Blast", type:"Fungal", symptoms:"Diamond-shaped lesions with dark borders, neck blast", cause:"Magnaporthe oryzae", prevention:"Resistant varieties, split nitrogen, maintain flooding, silicon", treatment:"Fungicides at heading stage"},
    {name:"Rice False Smut", type:"Fungal", symptoms:"Orange spore balls replacing grains", cause:"Ustilaginoidea virens", prevention:"Avoid excess nitrogen, timely fungicide at booting", treatment:"Fungicides"},
    {name:"Sheath Blight", type:"Fungal", symptoms:"Elliptical water-soaked lesions on sheath", cause:"Rhizoctonia solani", prevention:"Wider plant spacing, moderate nitrogen", treatment:"Fungicides"},
    {name:"Sheath Rot", type:"Fungal", symptoms:"Rotting of flag leaf sheath, poor grain filling", cause:"Sarocladium oryzae", prevention:"Balanced nutrition", treatment:"Fungicides"},
    {name:"Stem Rot", type:"Fungal", symptoms:"Black lesions on stem base, sclerotia, lodging", cause:"Sclerotium oryzae", prevention:"Crop rotation, good drainage", treatment:"Fungicides"},
    {name:"Tungro Virus", type:"Viral", symptoms:"Stunted plants, yellow-orange leaves, reduced tillering", cause:"Rice tungro viruses (green leafhopper)", prevention:"Resistant varieties, synchronous planting", treatment:"No cure; vector control"},
    {name:"Whorl Maggots", type:"Pest", symptoms:"Damaged central whorl, dead-heart like", cause:"Hydrellia philippina", prevention:"Early planting, water management", treatment:"Insecticides"},
    {name:"Not Rice or Pest", type:"Irrelevant", symptoms:"This image does not show rice leaves, panicles, or relevant pests", cause:"-", prevention:"-", treatment:"Please take a clear, close-up photo of rice leaves or pests only."}
];

// ====================== LOAD MODEL ======================
async function loadModel() {
    model = await tf.loadLayersModel('model/model.json');
    modelReady = true;
}
loadModel();

// ====================== CAMERA & LIVE (unchanged) ======================
// ... (same as before)

const webcam = document.getElementById('webcam');
const canvas = document.getElementById('canvas');
const ctx = canvas.getContext('2d');

let liveInterval = null;
let stream = null;

async function startCamera() {
    if (stream) return true;
    try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "environment" } });
        webcam.srcObject = stream;
        return true;
    } catch (err) {
        alert("Camera access denied or not available.");
        console.error(err);
        return false;
    }
}

function startLivePrediction() {
    if (!modelReady || liveInterval) return;
    startCamera().then(() => {
        liveInterval = setInterval(async () => {
            ctx.drawImage(webcam, 0, 0, 224, 224);
            const tensor = tf.browser.fromPixels(canvas).toFloat().div(255).expandDims();
            const preds = await model.predict(tensor).data();
            renderBars(preds, 'liveBars', 'liveWarning', 'liveTop', 'liveDetails');
        }, 600);
    });
}

document.getElementById('liveToggle').addEventListener('click', () => {
    const btn = document.getElementById('liveToggle');
    if (liveInterval) {
        clearInterval(liveInterval);
        liveInterval = null;
        btn.textContent = 'Resume Live Prediction';
    } else {
        startLivePrediction();
        btn.textContent = 'Pause Live Prediction';
    }
});

// ====================== RENDER BARS (NEW LOGIC - less aggressive rejection) ======================
function renderBars(predictions, barsId, warningId, topId, detailsId) {
    const container = document.getElementById(barsId);
    const warningDiv = document.getElementById(warningId);
    container.innerHTML = '';
    warningDiv.innerHTML = '';

    const maxIndex = predictions.indexOf(Math.max(...predictions));
    const maxProb = predictions[maxIndex];
    const maxPercent = (maxProb * 100).toFixed(1);
    const isRejectionClass = classes[maxIndex] === "Not Rice or Pest";
    const rejectionProb = predictions[classes.length - 1]; // probability of "Not Rice or Pest"
    const rejectionPercent = (rejectionProb * 100).toFixed(1);

    // Always show the probability bars (helpful for debugging/understanding)
    let hasVisible = false;
    predictions.forEach((prob, i) => {
        const perc = (prob * 100).toFixed(1);
        if (perc <= 1) return; // hide very low probabilities to keep clean
        hasVisible = true;
        const isRej = i === classes.length - 1;
        container.innerHTML += `
            <div class="bar-row">
                <div class="class-name">${classes[i]}${isRej ? ' ⚠️' : ''}</div>
                <div class="bar-container">
                    <div class="bar" style="width:${perc}%; background:${isRej ? '#c62828' : '#3c78e0'};"></div>
                </div>
                <div class="percent">${perc}%</div>
            </div>`;
    });

    // NEW REJECTION RULES - much less likely to false-reject real rice/pest images
    let showPrediction = true;
    let warningMessage = '';

    if (isRejectionClass && maxProb >= 0.68) {
        // Strong rejection - very likely not rice
        showPrediction = false;
        container.innerHTML = `<div class="rejection-message">
            <div style="font-size:18px; margin-bottom:12px;">Not a rice plant or pest</div>
            <div>This image appears to be unrelated (hand, background, etc.).<br>
            Please take a clear close-up of rice leaves or pests.</div>
        </div>`;
    } else if (rejectionProb >= 0.40) {
        // Medium-high rejection score → show warning but still give best rice guess
        warningMessage = `⚠️ The image may contain background/hand/other objects (${rejectionPercent}% chance of irrelevant). Result below is the best guess for rice/pest part.`;
        warningDiv.innerHTML = `<div class="warning-banner">${warningMessage}</div>`;
    } else if (maxProb < 0.50) {
        // Very low confidence overall
        warningMessage = `⚠️ Low overall confidence (${maxPercent}%). The image may be blurry or unclear.`;
        warningDiv.innerHTML = `<div class="warning-banner">${warningMessage}</div>`;
    }

    if (showPrediction && hasVisible) {
        document.getElementById(topId).innerHTML = `
            <strong>Top Prediction</strong><br>
            <span style="font-size:26px;color:#3c78e0;">${classes[maxIndex]}</span>
            <span style="font-size:18px;color:#666;"> (${maxPercent}% confidence)</span>`;
        document.getElementById(topId).style.display = 'block';

        const info = diseaseInfo[maxIndex];
        const detailsDiv = document.getElementById(detailsId);
        detailsDiv.innerHTML = `
            <h4>${info.name}</h4>
            <p><strong>Type:</strong> ${info.type}</p>
            <p><strong>Symptoms:</strong> ${info.symptoms}</p>
            <p><strong>Cause:</strong> ${info.cause}</p>
            <p><strong>Prevention:</strong> ${info.prevention}</p>
            <p><strong>Treatment / Control:</strong> ${info.treatment}</p>`;
        detailsDiv.style.display = 'block';
    } else if (showPrediction) {
        document.getElementById(topId).style.display = 'none';
        document.getElementById(detailsId).style.display = 'none';
    }
}

// ====================== UPLOAD (updated to use new render function) ======================
const uploadInput = document.getElementById('uploadInput');
const uploadedPreview = document.getElementById('uploadedPreview');
const uploadPlaceholder = document.getElementById('uploadPlaceholder');
const uploadResults = document.getElementById('uploadResults');
const predictUploadBtn = document.getElementById('predictUpload');

let selectedImageFile = null;

uploadInput.addEventListener('change', function(e) {
    const file = e.target.files[0];
    if (!file) return;

    selectedImageFile = file;
    uploadedPreview.src = URL.createObjectURL(file);
    uploadedPreview.style.display = 'block';
    uploadPlaceholder.style.display = 'none';
    uploadResults.style.display = 'block';

    document.getElementById('uploadBars').innerHTML = '';
    document.getElementById('uploadWarning').innerHTML = '';
    document.getElementById('uploadTop').style.display = 'none';
    document.getElementById('uploadDetails').style.display = 'none';
});

predictUploadBtn.addEventListener('click', async () => {
    if (!selectedImageFile) {
        alert("Please choose an image first.");
        return;
    }
    if (!modelReady) {
        alert("Model is still loading... please wait a moment.");
        return;
    }

    document.getElementById('uploadBars').innerHTML = '<p style="color:#555; text-align:center;">Analyzing image...</p>';

    try {
        const img = new Image();
        img.src = URL.createObjectURL(selectedImageFile);
        await new Promise(resolve => { img.onload = resolve; });

        const tempCanvas = document.createElement('canvas');
        tempCanvas.width = tempCanvas.height = 224;
        const tempCtx = tempCanvas.getContext('2d');
        tempCtx.drawImage(img, 0, 0, 224, 224);

        const tensor = tf.browser.fromPixels(tempCanvas).toFloat().div(255).expandDims();
        const preds = await model.predict(tensor).data();

        renderBars(preds, 'uploadBars', 'uploadWarning', 'uploadTop', 'uploadDetails');
        tensor.dispose();
    } catch (err) {
        console.error(err);
        document.getElementById('uploadBars').innerHTML = '<p style="color:#d32f2f; text-align:center;">Error analyzing image. Try another photo.</p>';
    }
});
</script>
</body>
</html>